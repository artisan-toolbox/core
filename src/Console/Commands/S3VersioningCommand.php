<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Console\Commands;

use Aws\Middleware;
use Exception;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use InvalidArgumentException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UnexpectedValueException;

#[Description('Enable or suspend versioning on an S3 bucket.')]
#[Signature('core:s3-versioning
    {action? : enable or suspend}
    {--disk= : Name of a Laravel S3 disk}')]
final class S3VersioningCommand extends Command
{
    public function handle(FilesystemManager $filesystems): int
    {
        $name = $this->option('disk');

        try {
            throw_if($this->input->hasParameterOption('--disk') && (! is_string($name) || $name === ''), InvalidArgumentException::class, 'Provide a disk name after --disk.');

            $status = match ($this->argument('action')) {
                'enable' => 'Enabled',
                'suspend' => 'Suspended',
                default => throw new InvalidArgumentException('Choose enable or suspend.'),
            };

            $name ??= config('core.s3_versioning.disk', 's3');

            throw_if(! is_string($name) || $name === '', InvalidArgumentException::class, 'S3 versioning requires a named filesystem disk.');
            throw_unless(class_exists(FlysystemS3Adapter::class), LogicException::class, 'Install league/flysystem-aws-s3-v3 to manage S3 bucket versioning.');

            $this->validateDisk($name, config("filesystems.disks.{$name}", []));
            $disk = $filesystems->disk($name);

            throw_unless($disk instanceof AwsS3V3Adapter, InvalidArgumentException::class, "Disk [{$name}] must use the Laravel S3 adapter.");

            $config = $disk->getConfig();
            $this->validateDisk($name, $config);
            $bucket = $config['bucket'] ?? null;

            throw_if(! is_string($bucket) || $bucket === '', InvalidArgumentException::class, "Disk [{$name}] requires an S3 bucket name.");

            $client = $disk->getClient();

            if ($status === 'Suspended') {
                $current = $client->getBucketVersioning(['Bucket' => $bucket])['Status'];

                throw_if($current === null, LogicException::class, 'S3 versioning has never been enabled on this bucket.');
                throw_unless(in_array($current, ['Enabled', 'Suspended'], true), UnexpectedValueException::class, 'S3 returned an unknown bucket versioning status.');
            }

            $command = $client->getCommand('PutBucketVersioning', [
                'Bucket' => $bucket,
                'VersioningConfiguration' => ['Status' => $status],
            ]);

            // Some S3-compatible providers require the checksum of the exact XML sent by the SDK.
            $command->getHandlerList()->appendBuild(Middleware::mapRequest(
                static fn (RequestInterface $request): RequestInterface => $request->withHeader(
                    'Content-MD5',
                    base64_encode(Utils::hash($request->getBody(), 'md5', true)),
                ),
            ));

            $client->execute($command);
            $this->info("Requested {$status} bucket versioning.");

            return self::SUCCESS;
        } catch (Exception $error) {
            $this->output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
    }

    /** @param array<string, mixed> $config */
    private function validateDisk(string $name, array $config): void
    {
        throw_if(
            ($config['driver'] ?? null) === 'scoped' || ($config['root'] ?? '') !== '' || ($config['prefix'] ?? '') !== '',
            InvalidArgumentException::class,
            "Disk [{$name}] is scoped. Bucket versioning requires an S3 disk with an empty root and prefix.",
        );

        throw_if((bool) ($config['read-only'] ?? false), LogicException::class, 'A read-only S3 disk cannot change versioning.');
    }
}
