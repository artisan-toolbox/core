<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use InvalidArgumentException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use LogicException;

final readonly class S3Versioning
{
    public function __construct(private FilesystemManager $filesystems) {}

    public function disk(?string $name = null): VersionedBucket
    {
        $name ??= config('core.s3_versioning.disk', 's3');

        throw_if(! is_string($name) || $name === '', InvalidArgumentException::class, 'S3 versioning requires a named filesystem disk.');

        throw_unless(class_exists(FlysystemS3Adapter::class), LogicException::class, 'Install league/flysystem-aws-s3-v3 to manage S3 bucket versioning.');

        $this->requireUnscoped($name, config("filesystems.disks.{$name}", []));
        $disk = $this->filesystems->disk($name);

        throw_unless($disk instanceof AwsS3V3Adapter, InvalidArgumentException::class, "Disk [{$name}] must use the Laravel S3 adapter.");

        $config = $disk->getConfig();
        $this->requireUnscoped($name, $config);
        $bucket = $config['bucket'] ?? null;

        throw_if(! is_string($bucket) || $bucket === '', InvalidArgumentException::class, "Disk [{$name}] requires an S3 bucket name.");

        return new VersionedBucket($disk->getClient(), $bucket, (bool) ($config['read-only'] ?? false));
    }

    /** @param array<string, mixed> $config */
    private function requireUnscoped(string $name, array $config): void
    {
        throw_if(
            ($config['driver'] ?? null) === 'scoped' || ($config['root'] ?? '') !== '' || ($config['prefix'] ?? '') !== '',
            InvalidArgumentException::class,
            "Disk [{$name}] is scoped. Bucket versioning requires an S3 disk with an empty root and prefix.",
        );
    }
}
