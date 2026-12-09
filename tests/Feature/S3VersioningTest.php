<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;

function mockS3Versioning(Result|Closure ...$responses): MockHandler
{
    $handler = new MockHandler($responses);

    config(['filesystems.disks.archive' => [
        'driver' => 's3',
        'bucket' => 'versioning-test',
        'key' => 'example-key',
        'secret' => 'example-secret',
        'region' => 'us-east-1',
        'handler' => $handler,
    ]]);

    Storage::forgetDisk('archive');

    return $handler;
}

it('enables S3 bucket versioning on the configured default disk', function () {
    config(['core.s3_versioning.disk' => 'archive']);

    $handler = mockS3Versioning(function (CommandInterface $command, RequestInterface $request): Result {
        expect($command->getName())->toBe('PutBucketVersioning')
            ->and($command['Bucket'])->toBe('versioning-test')
            ->and($command['VersioningConfiguration'])->toBe(['Status' => 'Enabled'])
            ->and($request->getHeaderLine('Content-MD5'))->toBe(base64_encode(md5((string) $request->getBody(), true)));

        return new Result;
    });

    $this->artisan('core:s3-versioning', ['action' => 'enable'])
        ->expectsOutputToContain('Requested Enabled bucket versioning.')
        ->assertSuccessful();

    expect($handler)->toHaveCount(0);
});

it('suspends S3 bucket versioning on an explicitly selected disk', function () {
    $handler = mockS3Versioning(
        function (CommandInterface $command): Result {
            expect($command->getName())->toBe('GetBucketVersioning')
                ->and($command['Bucket'])->toBe('versioning-test');

            return new Result(['Status' => 'Enabled']);
        },
        function (CommandInterface $command): Result {
            expect($command->getName())->toBe('PutBucketVersioning')
                ->and($command['Bucket'])->toBe('versioning-test')
                ->and($command['VersioningConfiguration'])->toBe(['Status' => 'Suspended']);

            return new Result;
        },
    );

    $this->artisan('core:s3-versioning', ['action' => 'suspend', '--disk' => 'archive'])
        ->expectsOutputToContain('Requested Suspended bucket versioning.')
        ->assertSuccessful();

    expect($handler)->toHaveCount(0);
});

it('refuses to suspend a bucket that has never had versioning enabled', function () {
    $handler = mockS3Versioning(new Result);

    $this->artisan('core:s3-versioning', ['action' => 'suspend', '--disk' => 'archive'])
        ->expectsOutputToContain('S3 versioning has never been enabled on this bucket.')
        ->assertFailed();

    expect($handler->getLastCommand()->getName())->toBe('GetBucketVersioning');
});

it('rejects a scoped Laravel disk before changing bucket versioning', function () {
    $handler = mockS3Versioning(new Result);
    config(['filesystems.disks.reports' => [
        'driver' => 'scoped',
        'disk' => 'archive',
        'prefix' => 'reports',
    ]]);

    $this->artisan('core:s3-versioning', ['action' => 'enable', '--disk' => 'reports'])
        ->expectsOutputToContain('Bucket versioning requires an S3 disk with an empty root and prefix.')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
});

it('rejects a disk with a filesystem root or prefix before changing bucket versioning', function (string $key) {
    $handler = mockS3Versioning(new Result);
    config(["filesystems.disks.archive.{$key}" => 'tenant-files']);

    $this->artisan('core:s3-versioning', ['action' => 'enable', '--disk' => 'archive'])
        ->expectsOutputToContain('Bucket versioning requires an S3 disk with an empty root and prefix.')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
})->with(['root', 'prefix']);

it('rejects a read-only disk before contacting S3', function () {
    $handler = mockS3Versioning(new Result);
    config(['filesystems.disks.archive.read-only' => true]);

    $this->artisan('core:s3-versioning', ['action' => 'enable', '--disk' => 'archive'])
        ->expectsOutputToContain('A read-only S3 disk cannot change versioning')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
});

it('requires an explicit versioning action', function () {
    config(['core.s3_versioning.disk' => 'archive']);
    $handler = mockS3Versioning(new Result);

    $this->artisan('core:s3-versioning')
        ->expectsOutputToContain('Choose enable or suspend.')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
});

it('rejects removed S3 actions before contacting the bucket', function (string $action) {
    $handler = mockS3Versioning(new Result);

    $this->artisan('core:s3-versioning', ['action' => $action, '--disk' => 'archive'])
        ->expectsOutputToContain('Choose enable or suspend.')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
})->with(['status', 'list', 'summary', 'prune']);
