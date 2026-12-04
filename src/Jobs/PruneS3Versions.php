<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Jobs;

use ArtisanToolbox\Core\Storage\PruneHandoff;
use ArtisanToolbox\Core\Storage\RetentionReport;
use ArtisanToolbox\Core\Storage\S3Versioning;
use ArtisanToolbox\Core\Storage\VersionedBucket;
use ArtisanToolbox\Core\Storage\VersionPruneScan;
use DateTimeImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class PruneS3Versions implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    private string $sweep;

    private DateTimeImmutable $expiresAt;

    private int $generation = 0;

    private ?string $target = null;

    private ?VersionPruneScan $initialScan = null;

    public function __construct(
        public readonly ?string $disk = null,
        public readonly string $prefix = '',
        public readonly int $depth = 0,
        public readonly bool $apply = false,
    ) {
        throw_if($depth < 0, InvalidArgumentException::class, 'S3 prune depth must be a nonnegative integer.');
        throw_if($depth > 0 && $prefix !== '' && ! str_ends_with($prefix, '/'), InvalidArgumentException::class, 'Use a trailing slash on the S3 prefix when splitting by folder.');

        $this->sweep = Str::uuid()->toString();
        $this->expiresAt = DateTimeImmutable::createFromInterface(now('UTC')->addDays(2));
    }

    public function handle(S3Versioning $versioning): ?RetentionReport
    {
        $bucket = $versioning->disk($this->disk);

        if ($this->job === null || $this->job instanceof SyncJob) {
            $connection = $this->job?->getConnectionName();
            throw_if(
                $connection !== null && $connection !== 'sync' && config("queue.connections.{$connection}.driver") !== 'sync',
                LogicException::class,
                'S3 pruning cannot run inline through a deferred queue connection.',
            );

            if ($this->depth === 0) {
                return $bucket->prune($this->prefix, $this->apply);
            }

            return $this->runSynchronously($bucket, $bucket->newPruneScan(), $this->prefix, $this->depth);
        }

        $this->runQueued($bucket);

        return null;
    }

    /** @internal */
    public static function requireDurableConnection(mixed $connection): string
    {
        $driver = is_string($connection) ? config("queue.connections.{$connection}.driver") : null;
        throw_if(
            ! is_string($connection) || ! is_string($driver) || in_array($driver, ['sync', 'null', 'deferred', 'background', 'failover'], true),
            InvalidArgumentException::class,
            'Use a durable Laravel queue connection with --queued.',
        );

        return $connection;
    }

    private function runSynchronously(VersionedBucket $bucket, VersionPruneScan $scan, string $prefix, int $depth): RetentionReport
    {
        $scanned = $eligible = $deleted = 0;
        $report = $bucket->pruneScan(
            $scan,
            $prefix,
            $this->apply,
            direct: $depth > 0,
            onFolder: function (string $folder) use ($bucket, $scan, $depth, &$scanned, &$eligible, &$deleted): void {
                $child = $this->runSynchronously($bucket, $scan->forChild(), $folder, $depth - 1);
                $scanned += $child->scanned;
                $eligible += $child->eligible;
                $deleted += $child->deleted;
            },
            queued: false,
        );

        return new RetentionReport($report->scanned + $scanned, $report->eligible + $eligible, $report->deleted + $deleted);
    }

    private function runQueued(VersionedBucket $bucket): void
    {
        $this->requireFreshSweep();
        $target = $bucket->target();
        throw_if($this->target !== null && $this->target !== $target, RuntimeException::class, 'The S3 disk target changed during pruning. Start a new sweep.');
        $this->target = $target;
        $cache = Cache::store();
        $store = $cache->getStore();
        throw_if(! $store instanceof LockProvider || $store instanceof ArrayStore || $store instanceof NullStore || $store instanceof FailoverStore, LogicException::class, 'Queued S3 pruning requires a persistent Laravel cache with atomic locks, shared by the workers.');

        $key = 'core:s3-prune:v1:'.hash('sha256', $this->sweep."\0".$this->prefix);

        try {
            $store->lock($key.':lock', $this->timeout + 15)->block(2, function () use ($cache, $key, $bucket): void {
                $this->runLocked($cache, $key, $bucket);
            });
        } catch (LockTimeoutException) {
            $this->release(20);
        }
    }

    private function runLocked(Repository $cache, string $key, VersionedBucket $bucket): void
    {
        $handoff = PruneHandoff::restore($cache->get($key));
        throw_if($handoff !== null && $handoff->target !== $this->target, RuntimeException::class, 'The S3 disk target changed during pruning. Start a new sweep.');

        if ($handoff !== null && $handoff->generation > $this->generation) {
            return;
        }

        if ($handoff === null || $handoff->generation !== $this->generation) {
            throw_if(
                $this->generation > 0 && ($handoff === null || $handoff->generation !== $this->generation - 1 || ! $handoff->scan->hasMore()),
                RuntimeException::class,
                'The S3 prune checkpoint is missing or no longer usable. Start a new sweep.',
            );

            $scan = clone ($handoff->scan ?? $this->initialScan ?? $bucket->newPruneScan());
            $folders = [];
            $report = $bucket->pruneScan(
                $scan,
                $this->prefix,
                $this->apply,
                direct: $this->depth > 0,
                onFolder: static function (string $folder) use (&$folders): void {
                    $folders[] = $folder;
                },
                queued: true,
            );

            $handoff = new PruneHandoff($this->generation, $bucket->target(), $scan, $folders);
            $this->save($cache, $key, $handoff);
            Log::info('S3 version retention slice completed.', [
                'sweep' => $this->sweep,
                'disk' => $this->disk,
                'prefix' => $this->prefix,
                'apply' => $this->apply,
                'scanned' => $report->scanned,
                'eligible' => $report->eligible,
                'deleted' => $report->deleted,
            ]);
        }

        $this->publish($cache, $key, $handoff);
    }

    private function publish(Repository $cache, string $key, PruneHandoff $handoff): void
    {
        foreach (array_slice($handoff->folders, $handoff->publishedFolders) as $folder) {
            $this->requireFreshSweep();
            Bus::dispatch($this->fork($folder, $this->depth - 1, 0, $handoff->scan->forChild()));
            $handoff->publishedFolders++;
            $this->save($cache, $key, $handoff);
        }

        if ($handoff->scan->hasMore() && ! $handoff->publishedContinuation) {
            $this->requireFreshSweep();
            Bus::dispatch($this->fork($this->prefix, $this->depth, $this->generation + 1));
            $handoff->publishedContinuation = true;
            $this->save($cache, $key, $handoff);
        }
    }

    private function save(Repository $cache, string $key, PruneHandoff $handoff): void
    {
        $this->requireFreshSweep();
        throw_unless($cache->put($key, $handoff->checkpoint(), $this->expiresAt), RuntimeException::class, 'Could not persist the S3 prune checkpoint.');
    }

    private function requireFreshSweep(): void
    {
        throw_if($this->expiresAt <= now('UTC'), RuntimeException::class, 'The queued S3 prune sweep expired. Start a new sweep.');
    }

    private function fork(string $prefix, int $depth, int $generation, ?VersionPruneScan $scan = null): self
    {
        $job = new self($this->disk, $prefix, $depth, $this->apply);
        $job->sweep = $this->sweep;
        $job->expiresAt = $this->expiresAt;
        $job->generation = $generation;
        $job->target = $this->target;
        $job->initialScan = $scan;

        $connection = self::requireDurableConnection($this->job?->getConnectionName());

        return $job->onConnection($connection)->onQueue($this->queue ?? $this->job?->getQueue());
    }
}
