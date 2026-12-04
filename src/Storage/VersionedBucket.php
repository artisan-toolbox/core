<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use Aws\CommandInterface;
use Aws\Middleware;
use Aws\ResultInterface;
use Aws\S3\S3ClientInterface;
use Closure;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use UnexpectedValueException;

final readonly class VersionedBucket
{
    public function __construct(
        private S3ClientInterface $client,
        public string $bucket,
        private bool $readOnly = false,
    ) {}

    public function status(): VersioningStatus
    {
        return $this->readStatus();
    }

    /** @param array<string, mixed> $requestOptions */
    private function readStatus(bool $deleting = false, array $requestOptions = []): VersioningStatus
    {
        $result = $this->client->getBucketVersioning([...$requestOptions, 'Bucket' => $this->bucket]);

        throw_if($deleting && $result['MFADelete'] === 'Enabled', LogicException::class, 'Applying retention is unavailable while S3 MFA Delete is enabled.');

        return match ($result['Status']) {
            null => VersioningStatus::Unversioned,
            'Enabled' => VersioningStatus::Enabled,
            'Suspended' => VersioningStatus::Suspended,
            default => throw new UnexpectedValueException('S3 returned an unknown bucket versioning status.'),
        };
    }

    public function enable(): void
    {
        $this->requireWritable();
        $this->setStatus(VersioningStatus::Enabled);
    }

    public function suspend(): void
    {
        $this->requireWritable();

        throw_if($this->status() === VersioningStatus::Unversioned, LogicException::class, 'S3 versioning has never been enabled on this bucket.');

        $this->setStatus(VersioningStatus::Suspended);
    }

    private function setStatus(VersioningStatus $status): void
    {
        $this->executeWithChecksum($this->client->getCommand('PutBucketVersioning', [
            'Bucket' => $this->bucket,
            'VersioningConfiguration' => ['Status' => $status->value],
        ]));
    }

    /** @return LazyCollection<int, ObjectVersion> */
    public function versions(string $prefix = ''): LazyCollection
    {
        return LazyCollection::make(fn () => (new VersionListing($this->client, $this->bucket))->read($prefix));
    }

    public function summary(string $prefix = ''): VersionSummary
    {
        $versions = $markers = $bytes = $latest = $latestBytes = 0;
        foreach ($this->versions($prefix) as $version) {
            if ($version->isDeleteMarker) {
                $markers++;

                continue;
            }

            $versions++;
            $bytes += $version->size;

            if ($version->isLatest) {
                $latest++;
                $latestBytes += $version->size;
            }
        }

        return new VersionSummary($versions, $markers, $bytes, $latest, $latestBytes);
    }

    public function prune(string $prefix = '', bool $apply = false): RetentionReport
    {
        if ($apply) {
            $this->requireWritable();
        }

        $retention = $this->retention();
        $this->requireEnabled($apply);
        $versions = (new VersionListing($this->client, $this->bucket))->read($prefix, prefetch: $apply);

        return $this->applyRetention($retention->classify($versions), $apply);
    }

    /** @internal */
    public function target(): string
    {
        return hash('sha256', (string) $this->client->getEndpoint()."\0".$this->bucket);
    }

    /** @internal */
    public function newPruneScan(): VersionPruneScan
    {
        return new VersionPruneScan($this->retention());
    }

    /**
     * @internal
     *
     * @param  Closure(string): void  $onFolder
     */
    public function pruneScan(
        VersionPruneScan $scan,
        string $prefix,
        bool $apply,
        bool $direct,
        Closure $onFolder,
        bool $queued,
    ): RetentionReport {
        if ($apply) {
            $this->requireWritable();
        }

        $options = $queued ? ['@http' => ['connect_timeout' => 2, 'timeout' => 6], '@retries' => 0] : [];
        $this->requireEnabled($apply, $options);
        $listing = new VersionListing($this->client, $this->bucket, $queued ? 100 : 1000, $options);
        $decisions = $scan->read($listing, $prefix, $direct, $queued ? 2 : PHP_INT_MAX, $onFolder);

        return $this->applyRetention($decisions, $apply, $options);
    }

    /**
     * @param  iterable<array{ObjectVersion, bool}>  $decisions
     * @param  array<string, mixed>  $requestOptions
     */
    private function applyRetention(iterable $decisions, bool $apply, array $requestOptions = []): RetentionReport
    {
        $scanned = $eligible = $deleted = 0;
        $historical = $currentMarkers = [];
        foreach ($decisions as [$version, $candidate]) {
            $scanned++;

            if (! $candidate) {
                continue;
            }

            $eligible++;

            if (! $apply) {
                continue;
            }

            $object = ['Key' => $version->key, 'VersionId' => $version->versionId];

            if ($version->isLatest) {
                $currentMarkers[] = $object;
            } else {
                $historical[] = $object;
            }

            if (count($historical) + count($currentMarkers) === 1000) {
                $deleted += $this->deleteBatch($historical, $requestOptions);
                $deleted += $this->deleteBatch($currentMarkers, $requestOptions);
                $historical = $currentMarkers = [];
            }
        }

        $deleted += $this->deleteBatch($historical, $requestOptions);
        $deleted += $this->deleteBatch($currentMarkers, $requestOptions);

        return new RetentionReport($scanned, $eligible, $deleted);
    }

    private function retention(): VersionRetention
    {
        return new VersionRetention(
            DateTimeImmutable::createFromInterface(now('UTC')),
            $this->retentionDays('edited_days', 15),
            $this->retentionDays('deleted_days', 30),
        );
    }

    private function retentionDays(string $key, int $default): int
    {
        $days = config("core.s3_versioning.{$key}", $default);

        throw_if(! is_int($days) || $days < 1, InvalidArgumentException::class, "core.s3_versioning.{$key} must be a positive integer.");

        return $days;
    }

    private function requireWritable(): void
    {
        throw_if($this->readOnly, LogicException::class, 'A read-only S3 disk cannot change versioning or apply retention.');
    }

    /** @param array<string, mixed> $requestOptions */
    private function requireEnabled(bool $deleting, array $requestOptions = []): void
    {
        throw_if($this->readStatus($deleting, $requestOptions) !== VersioningStatus::Enabled, LogicException::class, 'Pruning requires an S3 bucket with versioning Enabled.');
    }

    /**
     * @param  list<array{Key: string, VersionId: string}>  $objects
     * @param  array<string, mixed>  $requestOptions
     */
    private function deleteBatch(array $objects, array $requestOptions): int
    {
        if ($objects === []) {
            return 0;
        }

        $pending = [];
        foreach ($objects as $object) {
            foreach ($object as $identifier) {
                // CR is normalized to LF by XML parsers, even when the input is valid XML.
                if (preg_match('/\A[\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $identifier) !== 1) {
                    throw new RuntimeException('Cannot serialize this S3 version safely in DeleteObjects: '.json_encode($object, JSON_INVALID_UTF8_SUBSTITUTE));
                }
            }

            $pending[$object['Key']][$object['VersionId']] = true;
        }

        $this->requireEnabled(true, $requestOptions);
        $result = $this->executeWithChecksum($this->client->getCommand('DeleteObjects', [
            ...$requestOptions,
            'Bucket' => $this->bucket,
            'Delete' => ['Objects' => $objects, 'Quiet' => false],
        ]));

        if (($errors = $result['Errors'] ?? []) !== []) {
            throw new RuntimeException('S3 rejected version deletions: '.json_encode($errors, JSON_INVALID_UTF8_SUBSTITUTE));
        }

        foreach ($result['Deleted'] ?? [] as $item) {
            $key = $item['Key'] ?? null;
            $id = $item['VersionId'] ?? $item['DeleteMarkerVersionId'] ?? null;

            throw_if(! is_string($key) || ! is_string($id) || ! isset($pending[$key][$id]), UnexpectedValueException::class, 'S3 acknowledged an unexpected version deletion.');
            unset($pending[$key][$id]);

            if ($pending[$key] === []) {
                unset($pending[$key]);
            }
        }

        if ($pending !== []) {
            $key = array_key_first($pending);
            $missing = ['Key' => (string) $key, 'VersionId' => (string) array_key_first($pending[$key])];

            throw new UnexpectedValueException('S3 did not acknowledge a requested version deletion: '.json_encode($missing, JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return count($objects);
    }

    private function executeWithChecksum(CommandInterface $command): ResultInterface
    {
        // Sign the exact XML sent by the SDK. Some S3-compatible providers require Content-MD5.
        $command->getHandlerList()->appendBuild(Middleware::mapRequest(
            static fn (RequestInterface $request): RequestInterface => $request->withHeader(
                'Content-MD5',
                base64_encode(Utils::hash($request->getBody(), 'md5', true)),
            ),
        ));

        return $this->client->execute($command);
    }
}
