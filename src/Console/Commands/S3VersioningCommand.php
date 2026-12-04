<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Console\Commands;

use ArtisanToolbox\Core\Jobs\PruneS3Versions;
use ArtisanToolbox\Core\Storage\RetentionReport;
use ArtisanToolbox\Core\Storage\S3Versioning;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Description('Inspect bucket versioning and preview or apply retention to S3 version history.')]
#[Signature('core:s3-versioning
    {action=status : status, enable, suspend, list, summary, or prune}
    {--disk= : Name of a Laravel S3 disk}
    {--prefix= : Limit list, summary, or prune to keys beginning with this prefix}
    {--depth=0 : Number of folder levels to split during prune}
    {--queued : Dispatch prune to a durable Laravel queue}
    {--connection= : Laravel connection for queued pruning}
    {--queue= : Laravel queue name for queued pruning}
    {--apply : Permanently delete eligible versions during prune}')]
final class S3VersioningCommand extends Command
{
    public function handle(S3Versioning $versioning): int
    {
        $action = $this->argument('action');
        $prefix = $this->option('prefix');
        $apply = $this->option('apply') === true;
        $disk = $this->option('disk');

        try {
            throw_if($this->input->hasParameterOption('--disk') && (! is_string($disk) || $disk === ''), InvalidArgumentException::class, 'Provide a disk name after --disk.');

            throw_if($this->input->hasParameterOption('--prefix') && (! is_string($prefix) || $prefix === ''), InvalidArgumentException::class, 'Provide a nonempty key prefix after --prefix, or omit the option for the whole bucket.');

            throw_unless(in_array($action, ['status', 'enable', 'suspend', 'list', 'summary', 'prune'], true), InvalidArgumentException::class, 'Choose status, enable, suspend, list, summary, or prune.');

            throw_if($apply && $action !== 'prune', InvalidArgumentException::class, 'Use --apply only with prune.');

            throw_if($prefix !== null && ! in_array($action, ['list', 'summary', 'prune'], true), InvalidArgumentException::class, 'Bucket versioning applies to the whole bucket. Use --prefix only with list, summary, or prune.');

            throw_if($action !== 'prune' && $this->input->hasParameterOption(['--depth', '--queued', '--connection', '--queue']), InvalidArgumentException::class, 'Folder depth and queue options are available only for prune.');

            $disk = is_string($disk) ? $disk : null;
            $prefix = is_string($prefix) ? $prefix : '';

            if ($action === 'prune') {
                return $this->prune($disk, $prefix, $apply);
            }

            $bucket = $versioning->disk($disk);

            switch ($action) {
                case 'status':
                    $this->line($bucket->status()->value);

                    break;
                case 'enable':
                    $bucket->enable();
                    $this->info('Requested Enabled bucket versioning.');

                    break;
                case 'suspend':
                    $bucket->suspend();
                    $this->info('Requested Suspended bucket versioning.');

                    break;
                case 'list':
                    foreach ($bucket->versions($prefix) as $version) {
                        $this->output->writeln(json_encode([
                            ...get_object_vars($version),
                            'lastModified' => $version->lastModified->format(DATE_RFC3339_EXTENDED),
                        ], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                    }

                    break;
                case 'summary':
                    $this->line(json_encode($bucket->summary($prefix), JSON_THROW_ON_ERROR));

                    break;
            }

            return self::SUCCESS;
        } catch (Exception $error) {
            $this->output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
    }

    private function prune(?string $disk, string $prefix, bool $apply): int
    {
        $depth = filter_var($this->option('depth'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        throw_if($depth === false, InvalidArgumentException::class, 'S3 prune depth must be a nonnegative integer.');
        $job = new PruneS3Versions($disk, $prefix, $depth, $apply);
        $connection = $this->option('connection');
        $queue = $this->option('queue');

        if ($this->option('queued') === true) {
            $connection = PruneS3Versions::requireDurableConnection($connection ?? config('queue.default'));
            $queueName = $this->queueName($queue);
            Bus::dispatch($job->onConnection($connection)->onQueue($queueName));
            $this->info($apply ? 'S3 version retention queued.' : 'S3 version retention preview queued.');

            return self::SUCCESS;
        }

        throw_if($connection !== null || $queue !== null, InvalidArgumentException::class, 'Use --queued with --connection or --queue.');
        $report = Bus::dispatchNow($job);
        throw_unless($report instanceof RetentionReport, RuntimeException::class, 'S3 pruning did not return a retention report.');
        $this->line(($apply ? 'Applied' : 'Preview').' '.json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function queueName(mixed $option): ?string
    {
        if ($option === null && ! $this->input->hasParameterOption('--queue')) {
            return null;
        }

        throw_unless(is_string($option) && $option !== '', InvalidArgumentException::class, 'Provide a queue name after --queue.');

        return $option;
    }
}
