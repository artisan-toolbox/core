<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Facades\S3Versioning;
use ArtisanToolbox\Core\Jobs\PruneS3Versions;
use ArtisanToolbox\Core\Storage\ObjectVersion;
use ArtisanToolbox\Core\Storage\VersioningStatus;
use ArtisanToolbox\Core\Storage\VersionPage;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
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

function s3HistoryEntry(string $key, string $id, int $daysAgo, bool $latest = false, int $size = 10): array
{
    return [
        'Key' => rawurlencode($key),
        'VersionId' => $id,
        'LastModified' => now('UTC')->subDays($daysAgo)->toDateTimeImmutable(),
        'IsLatest' => $latest,
        'Size' => $size,
    ];
}

function s3HistoryPage(array $versions, array $markers = [], array $next = []): Result
{
    return new Result([
        'Versions' => $versions,
        'DeleteMarkers' => $markers,
        'EncodingType' => 'url',
        'IsTruncated' => $next !== [],
        ...$next,
    ]);
}

function s3FolderPage(array $folders, array $versions = [], array $markers = [], array $next = []): Result
{
    $page = s3HistoryPage($versions, $markers, $next);
    $page['CommonPrefixes'] = array_map(fn (string $folder): array => ['Prefix' => rawurlencode($folder)], $folders);

    return $page;
}

function s3VersioningEnabled(): Result
{
    return new Result(['Status' => 'Enabled']);
}

it('manages bucket status through the configured disk and Artisan command', function () {
    config(['core.s3_versioning.disk' => 'archive']);

    $handler = mockS3Versioning(
        new Result,
        function (CommandInterface $command, RequestInterface $request): Result {
            expect($command['VersioningConfiguration'])->toBe(['Status' => 'Enabled'])
                ->and($command['Bucket'])->toBe('versioning-test')
                ->and($request->getHeaderLine('Content-MD5'))->toBe(base64_encode(md5((string) $request->getBody(), true)));

            return new Result;
        },
        s3VersioningEnabled(),
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['VersioningConfiguration'])->toBe(['Status' => 'Suspended']);

            return new Result;
        },
        new Result(['Status' => 'Suspended']),
    );

    $bucket = S3Versioning::disk();

    expect($bucket->status())->toBe(VersioningStatus::Unversioned);

    $bucket->enable();

    $this->artisan('core:s3-versioning')
        ->expectsOutputToContain('Enabled')
        ->assertSuccessful();

    $bucket->suspend();

    expect($bucket->status())->toBe(VersioningStatus::Suspended)
        ->and($handler)->toHaveCount(0);
});

it('rejects a scoped Laravel disk before bucket-wide operations', function () {
    $handler = mockS3Versioning(new Result);
    config(['filesystems.disks.reports' => [
        'driver' => 'scoped',
        'disk' => 'archive',
        'prefix' => 'reports',
    ]]);

    $this->artisan('core:s3-versioning', ['--disk' => 'reports'])->assertFailed();

    expect($handler)->toHaveCount(1);
});

it('rejects a disk with a filesystem root before bucket-wide pruning', function () {
    $handler = mockS3Versioning(s3VersioningEnabled());
    config(['filesystems.disks.archive.root' => 'tenant-files']);

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->expectsOutputToContain('Bucket versioning requires an S3 disk with an empty root and prefix.')
        ->assertFailed();

    expect($handler)->toHaveCount(1);
});

it('streams encoded bucket keys and both pagination markers across a split history', function () {
    $key = 'reports/a + %20.pdf';
    $handler = mockS3Versioning(
        function (CommandInterface $command) use ($key): Result {
            expect($command['Prefix'])->toBe('reports/')
                ->and($command['EncodingType'])->toBe('url')
                ->and(isset($command['KeyMarker']))->toBeFalse();

            return s3HistoryPage([s3HistoryEntry($key, 'current +/%', 1, latest: true)], next: [
                'NextKeyMarker' => rawurlencode($key),
                'NextVersionIdMarker' => 'current +/%',
            ]);
        },
        function (CommandInterface $command) use ($key): Result {
            expect($command['KeyMarker'])->toBe($key)
                ->and($command['VersionIdMarker'])->toBe('current +/%');

            return s3HistoryPage(
                [s3HistoryEntry($key, 'original', 40)],
                [s3HistoryEntry($key, 'old-marker', 20)],
            );
        },
    );

    $versions = S3Versioning::disk('archive')->versions('reports/');

    expect($handler)->toHaveCount(2);
    expect($versions->take(3)->map(fn ($version): array => [$version->key, $version->versionId, $version->isLatest, $version->isDeleteMarker])->all())
        ->toBe([
            [$key, 'current +/%', true, false],
            [$key, 'old-marker', false, true],
            [$key, 'original', false, false],
        ]);
    expect($handler)->toHaveCount(0);
});

it('treats numeric-looking keys as distinct continuation cursors', function () {
    $handler = mockS3Versioning(
        s3HistoryPage([s3HistoryEntry('0e1', 'null', 10, latest: true)], next: [
            'NextKeyMarker' => '0e1',
            'NextVersionIdMarker' => 'null',
        ]),
        s3HistoryPage([s3HistoryEntry('0e2', 'null', 10, latest: true)], next: [
            'NextKeyMarker' => '0e2',
            'NextVersionIdMarker' => 'null',
        ]),
        s3HistoryPage([s3HistoryEntry('0e3', 'null', 10, latest: true)]),
    );

    expect(S3Versioning::disk('archive')->versions()->pluck('key')->all())->toBe(['0e1', '0e2', '0e3'])
        ->and($handler)->toHaveCount(0);
});

it('reads the last key on version-only and folder-only pages without deprecated offsets', function () {
    $version = new ObjectVersion('file', 'v1', new DateTimeImmutable, true, false, 1);
    $this->withoutDeprecationHandling();

    expect((new VersionPage([$version], [], null))->lastKey())->toBe('file')
        ->and((new VersionPage([], ['folder/'], null))->lastKey())->toBe('folder/')
        ->and((new VersionPage([], [], null))->lastKey())->toBeNull();
});

it('summarizes current and historic bytes without counting delete markers as objects', function () {
    mockS3Versioning(s3HistoryPage([
        [...s3HistoryEntry('a', 'v2', 1, latest: true), 'Size' => '50'],
        s3HistoryEntry('a', 'v1', 35, size: 35),
        s3HistoryEntry('b', 'v1', 50, size: 20),
    ], [
        s3HistoryEntry('b', 'marker', 10, latest: true),
    ]));

    $summary = S3Versioning::disk('archive')->summary();

    expect($summary->versions)->toBe(3)
        ->and($summary->deleteMarkers)->toBe(1)
        ->and($summary->bytes)->toBe(105)
        ->and($summary->latestVersions)->toBe(1)
        ->and($summary->latestBytes)->toBe(50);
});

it('retains data from the overwrite or delete time and previews without any writes', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('edit-expired', 'head', 15, latest: true),
            s3HistoryEntry('edit-expired', 'old', 100),
            s3HistoryEntry('edit-recent', 'head', 14, latest: true),
            s3HistoryEntry('edit-recent', 'old', 100),
            s3HistoryEntry('removed-expired', 'old', 100),
            s3HistoryEntry('removed-recent', 'old', 100),
            s3HistoryEntry('untouched', 'head', 150, latest: true),
            s3HistoryEntry('with-null-version', 'head', 25, latest: true),
            s3HistoryEntry('with-null-version', 'null', 100),
        ], [
            s3HistoryEntry('removed-expired', 'tombstone', 30, latest: true),
            s3HistoryEntry('removed-recent', 'tombstone', 29, latest: true),
        ]),
    );

    $report = S3Versioning::disk('archive')->prune();

    expect($report->scanned)->toBe(11)
        ->and($report->eligible)->toBe(3)
        ->and($report->deleted)->toBe(0)
        ->and($handler)->toHaveCount(0)
        ->and($handler->getLastCommand()->getName())->toBe('ListObjectVersions');
});

it('expires an orphaned current delete marker when its deletion window ends', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([], [
            s3HistoryEntry('expired', 'old-marker', 30, latest: true),
            s3HistoryEntry('protected', 'recent-marker', 29, latest: true),
        ]),
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Delete']['Objects'])->toBe([['Key' => 'expired', 'VersionId' => 'old-marker']]);

            return new Result(['Deleted' => [['Key' => 'expired', 'DeleteMarkerVersionId' => 'old-marker']]]);
        },
    );

    $report = S3Versioning::disk('archive')->prune(apply: true);

    expect($report->scanned)->toBe(2)
        ->and($report->eligible)->toBe(1)
        ->and($report->deleted)->toBe(1)
        ->and($handler)->toHaveCount(0);
});

it('removes the current marker only after S3 confirms removal of its paginated history', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([], [s3HistoryEntry('report', 'marker', 30, latest: true)], next: [
            'NextKeyMarker' => 'report',
            'NextVersionIdMarker' => 'marker',
        ]),
        s3HistoryPage([s3HistoryEntry('report', 'old', 90)]),
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Delete']['Objects'])->toBe([['Key' => 'report', 'VersionId' => 'old']]);

            return new Result(['Deleted' => $command['Delete']['Objects']]);
        },
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Delete']['Objects'])->toBe([['Key' => 'report', 'VersionId' => 'marker']]);

            return new Result(['Deleted' => $command['Delete']['Objects']]);
        },
    );

    $report = S3Versioning::disk('archive')->prune(apply: true);

    expect($report->scanned)->toBe(2)
        ->and($report->eligible)->toBe(2)
        ->and($report->deleted)->toBe(2)
        ->and($handler)->toHaveCount(0);
});

it('keeps an expired current marker while a legacy version remains', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage(
            [s3HistoryEntry('report', 'old', 70), s3HistoryEntry('report', 'null', 90)],
            [s3HistoryEntry('report', 'marker', 31, latest: true)],
        ),
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Delete']['Objects'])->toBe([['Key' => 'report', 'VersionId' => 'old']]);

            return new Result(['Deleted' => $command['Delete']['Objects']]);
        },
    );

    $report = S3Versioning::disk('archive')->prune(apply: true);

    expect($report->scanned)->toBe(3)
        ->and($report->eligible)->toBe(1)
        ->and($report->deleted)->toBe(1)
        ->and($handler)->toHaveCount(0);
});

it('keeps the current delete marker when its historical version cannot be removed', function () {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage(
            [s3HistoryEntry('report', 'old', 90)],
            [s3HistoryEntry('report', 'marker', 40, latest: true)],
        ),
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Delete']['Objects'])->toBe([['Key' => 'report', 'VersionId' => 'old']]);

            return new Result(['Errors' => [['Key' => 'report', 'VersionId' => 'old', 'Code' => 'AccessDenied']]]);
        },
    );

    expect(fn () => S3Versioning::disk('archive')->prune(apply: true))
        ->toThrow(RuntimeException::class, 'AccessDenied');
    expect($handler)->toHaveCount(0);
});

it('refuses to prune an unversioned or suspended bucket before querying objects', function (Result $response) {
    $handler = mockS3Versioning($response);

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->assertFailed();

    expect($handler->getLastCommand()->getName())->toBe('GetBucketVersioning');
})->with([
    'never enabled' => [fn (): Result => new Result],
    'suspended' => [fn (): Result => new Result(['Status' => 'Suspended'])],
]);

it('deletes only the confirmed eligible version IDs after fetching the next page', function () {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('reports/a.pdf', 'head', 60, latest: true),
            s3HistoryEntry('reports/a.pdf', 'first-old', 61),
        ], next: [
            'NextKeyMarker' => rawurlencode('reports/a.pdf'),
            'NextVersionIdMarker' => 'first-old',
        ]),
        function (CommandInterface $command): Result {
            expect($command->getName())->toBe('ListObjectVersions')
                ->and($command['VersionIdMarker'])->toBe('first-old');

            return s3HistoryPage([
                s3HistoryEntry('reports/a.pdf', 'second-old', 62),
                s3HistoryEntry('reports/b.pdf', 'head', 40, latest: true),
            ]);
        },
        s3VersioningEnabled(),
        function (CommandInterface $command, RequestInterface $request): Result {
            expect($command->getName())->toBe('DeleteObjects')
                ->and($request->getHeaderLine('Content-MD5'))->toBe(base64_encode(md5((string) $request->getBody(), true)))
                ->and($command['Delete'])->toBe([
                    'Objects' => [
                        ['Key' => 'reports/a.pdf', 'VersionId' => 'first-old'],
                        ['Key' => 'reports/a.pdf', 'VersionId' => 'second-old'],
                    ],
                    'Quiet' => false,
                ]);

            return new Result(['Deleted' => $command['Delete']['Objects']]);
        },
    );

    $report = S3Versioning::disk('archive')->prune('reports/', apply: true);

    expect($report->scanned)->toBe(4)
        ->and($report->eligible)->toBe(2)
        ->and($report->deleted)->toBe(2)
        ->and($handler)->toHaveCount(0);
});

it('fails when the provider does not confirm all deletions', function (Result $deletion) {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('document', 'head', 50, latest: true),
            s3HistoryEntry('document', 'old', 60),
        ]),
        s3VersioningEnabled(),
        $deletion,
    );

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->assertFailed();

    expect($handler)->toHaveCount(0);
})->with([
    'object lock or permission denied' => [fn (): Result => new Result(['Errors' => [
        ['Key' => 'document', 'VersionId' => 'old', 'Code' => 'AccessDenied', 'Message' => 'Version is protected.'],
    ]])],
    'missing acknowledgement' => [fn (): Result => new Result],
]);

it('preserves versions whose successor could be a recent delete marker across a page boundary', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('report', 'head', 18, latest: true),
            s3HistoryEntry('report', 'edit', 20),
        ], next: ['NextKeyMarker' => 'report', 'NextVersionIdMarker' => 'edit']),
        s3HistoryPage([
            s3HistoryEntry('report', 'old', 70),
        ], [
            s3HistoryEntry('report', 'marker', 20),
        ]),
    );

    $report = S3Versioning::disk('archive')->prune(apply: true);

    expect($report->scanned)->toBe(4)
        ->and($report->eligible)->toBe(0)
        ->and($handler->getLastCommand()->getName())->toBe('ListObjectVersions');
});

it('aborts before writes if the provider suspends versioning during the scan', function () {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('report', 'head', 60, latest: true),
            s3HistoryEntry('report', 'old', 90),
        ]),
        new Result(['Status' => 'Suspended']),
    );

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->assertFailed();

    expect($handler->getLastCommand()->getName())->toBe('GetBucketVersioning');
});

it('previews retention with MFA Delete but refuses to apply it without a token', function () {
    $mfa = new Result(['Status' => 'Enabled', 'MFADelete' => 'Enabled']);
    $handler = mockS3Versioning($mfa, s3HistoryPage([]), $mfa);
    $bucket = S3Versioning::disk('archive');

    expect($bucket->prune()->scanned)->toBe(0)
        ->and(fn () => $bucket->prune(apply: true))->toThrow(LogicException::class, 'MFA Delete')
        ->and($handler)->toHaveCount(0)
        ->and($handler->getLastCommand()->getName())->toBe('GetBucketVersioning');
});

it('honors a long retention period without overflowing the cutoff', function () {
    config(['core.s3_versioning.edited_days' => PHP_INT_MAX]);

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('report', 'head', 60, latest: true),
            s3HistoryEntry('report', 'old', 90),
        ]),
    );

    expect(S3Versioning::disk('archive')->prune(apply: true)->eligible)->toBe(0)
        ->and($handler)->toHaveCount(0);
});

it('fails closed when a version listing omits the current entry for a key', function () {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([s3HistoryEntry('report', 'possibly-current', 100)]),
    );

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->assertFailed();

    expect($handler->getLastCommand()->getName())->toBe('ListObjectVersions');
});

it('rejects a current version ID that reappears as historical several pages later', function () {
    $this->freezeTime();

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage([
            s3HistoryEntry('report', 'head', 60, latest: true),
            s3HistoryEntry('report', 'old-a', 60),
        ], next: ['NextKeyMarker' => 'report', 'NextVersionIdMarker' => 'old-a']),
        s3HistoryPage([
            s3HistoryEntry('report', 'old-b', 60),
        ], next: ['NextKeyMarker' => 'report', 'NextVersionIdMarker' => 'old-b']),
        s3HistoryPage([s3HistoryEntry('report', 'head', 60)]),
    );

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--apply' => true])
        ->assertFailed();

    expect($handler->getLastCommand()->getName())->toBe('ListObjectVersions')
        ->and($handler)->toHaveCount(0);
});

it('streams a single key with thousands of versions and applies bounded delete batches', function (bool $isDeleted) {
    $this->freezeTime();

    $history = fn (int $start, int $end): array => array_map(
        fn (int $id): array => s3HistoryEntry('report', "version-{$id}", 100, latest: $id === 0),
        range($start, $end),
    );
    $confirm = fn (int $start, int $end): Closure => function (CommandInterface $command) use ($start, $end): Result {
        $expected = array_map(
            fn (int $id): array => ['Key' => 'report', 'VersionId' => "version-{$id}"],
            range($start, $end),
        );
        expect($command['Delete']['Objects'])->toBe($expected);

        return new Result(['Deleted' => $expected]);
    };

    $firstPage = $history(0, 999);
    $markers = $isDeleted ? [array_shift($firstPage)] : [];

    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        s3HistoryPage($firstPage, $markers, ['NextKeyMarker' => 'report', 'NextVersionIdMarker' => 'version-999']),
        s3HistoryPage($history(1000, 1999), next: ['NextKeyMarker' => 'report', 'NextVersionIdMarker' => 'version-1999']),
        s3HistoryPage($history(2000, 2002)),
        s3VersioningEnabled(),
        $confirm(1, 1000),
        s3VersioningEnabled(),
        $confirm(1001, 2000),
        s3VersioningEnabled(),
        $confirm(2001, 2002),
    );

    if ($isDeleted) {
        $handler->append(s3VersioningEnabled(), $confirm(0, 0));
    }

    $report = S3Versioning::disk('archive')->prune(apply: true);
    $expectedDeletions = $isDeleted ? 2003 : 2002;

    expect($report->scanned)->toBe(2003)
        ->and($report->eligible)->toBe($expectedDeletions)
        ->and($report->deleted)->toBe($expectedDeletions)
        ->and($handler)->toHaveCount(0);
})->with([
    'live object' => [false],
    'deleted object' => [true],
]);

it('processes files at each requested level and scans the entire subtree at depth zero', function () {
    $handler = mockS3Versioning(
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Prefix'])->toBe('assets/')
                ->and($command['Delimiter'])->toBe('/');

            return s3FolderPage(
                ['assets/model+hash/'],
                [s3HistoryEntry('assets/readme.txt', 'current', 20, latest: true), s3HistoryEntry('assets/readme.txt', 'old', 90)],
            );
        },
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Prefix'])->toBe('assets/model+hash/')
                ->and($command['Delimiter'])->toBe('/');

            return s3FolderPage(
                ['assets/model+hash/upload/'],
                [s3HistoryEntry('assets/model+hash/model.txt', 'current', 20, latest: true)],
            );
        },
        s3VersioningEnabled(),
        function (CommandInterface $command): Result {
            expect($command['Prefix'])->toBe('assets/model+hash/upload/')
                ->and(isset($command['Delimiter']))->toBeFalse();

            return s3HistoryPage(
                [s3HistoryEntry('assets/model+hash/upload/variants/thumb.png', 'file', 90)],
                [s3HistoryEntry('assets/model+hash/upload/variants/thumb.png', 'marker', 35, latest: true)],
            );
        },
    );

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--disk' => 'archive', '--prefix' => 'assets/', '--depth' => 2])
        ->expectsOutputToContain('Preview {"scanned":5,"eligible":3,"deleted":0}')
        ->assertSuccessful();

    expect($handler)->toHaveCount(0);
});

it('dispatches a root job on the chosen Laravel queue', function () {
    Bus::fake();

    $this->artisan('core:s3-versioning', [
        'action' => 'prune',
        '--disk' => 'archive',
        '--prefix' => 'assets/',
        '--depth' => 1,
        '--apply' => true,
        '--queued' => true,
        '--connection' => 'database',
        '--queue' => 's3-pruning',
    ])->expectsOutputToContain('S3 version retention queued.')->assertSuccessful();

    Bus::assertDispatched(fn (PruneS3Versions $job): bool => $job->disk === 'archive'
        && $job->prefix === 'assets/'
        && $job->depth === 1
        && $job->apply
        && $job->connection === 'database'
        && $job->queue === 's3-pruning');

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--queued' => true, '--connection' => 'sync'])
        ->expectsOutputToContain('Use a durable Laravel queue connection with --queued.')
        ->assertFailed();

    config(['queue.connections.prune-failover' => ['driver' => 'failover', 'connections' => ['database', 'deferred']]]);
    $this->artisan('core:s3-versioning', ['action' => 'prune', '--queued' => true, '--connection' => 'prune-failover'])
        ->expectsOutputToContain('Use a durable Laravel queue connection with --queued.')
        ->assertFailed();

    $this->artisan('core:s3-versioning', ['action' => 'prune', '--queued' => true, '--connection' => 'database', '--queue' => ''])
        ->expectsOutputToContain('Provide a queue name after --queue.')
        ->assertFailed();
});

function withS3PruneQueue(Closure $test): void
{
    $cachePath = sys_get_temp_dir().'/core-s3-prune-cache-'.bin2hex(random_bytes(8));
    config([
        'cache.default' => 's3-prune-test',
        'cache.serializable_classes' => false,
        'cache.stores.s3-prune-test' => ['driver' => 'file', 'path' => $cachePath],
    ]);
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    try {
        $test(Queue::connection('database'));
    } finally {
        Schema::dropIfExists('jobs');
        File::deleteDirectory($cachePath);
    }
}

function drainS3PruneQueue(QueueContract $queue): int
{
    $processed = 0;
    while (($job = $queue->pop('s3-pruning')) !== null) {
        $job->fire();
        $processed++;

        throw_if($processed > 10, RuntimeException::class, 'Too many unexpected S3 prune jobs.');
    }

    return $processed;
}

it('hands off folder-only pages and resumes scans through a real Laravel queue', function () {
    withS3PruneQueue(function (QueueContract $queue): void {
        $handler = mockS3Versioning(
            s3VersioningEnabled(),
            s3FolderPage(['assets/a/'], next: ['NextKeyMarker' => rawurlencode('assets/a/')]),
            function (CommandInterface $command): Result {
                expect($command['KeyMarker'])->toBe('assets/a/')
                    ->and(isset($command['VersionIdMarker']))->toBeFalse();

                return s3FolderPage(['assets/b/'], next: ['NextKeyMarker' => rawurlencode('assets/b/')]);
            },
            s3FolderPage(['assets/c/']),
            s3VersioningEnabled(),
            function (CommandInterface $command): Result {
                expect($command['Prefix'])->toBe('assets/a/')
                    ->and(isset($command['Delimiter']))->toBeFalse()
                    ->and($command['MaxKeys'])->toBe(100)
                    ->and($command['@http']['timeout'])->toBe(6);

                return s3HistoryPage([]);
            },
            s3VersioningEnabled(),
            function (CommandInterface $command): Result {
                expect($command['Prefix'])->toBe('assets/b/');

                return s3HistoryPage([]);
            },
            s3VersioningEnabled(),
            function (CommandInterface $command): Result {
                expect($command['Prefix'])->toBe('assets/')
                    ->and($command['KeyMarker'])->toBe('assets/b/');

                return s3FolderPage(['assets/c/']);
            },
            s3VersioningEnabled(),
            function (CommandInterface $command): Result {
                expect($command['Prefix'])->toBe('assets/c/');

                return s3HistoryPage([]);
            },
        );

        Bus::dispatch((new PruneS3Versions('archive', 'assets/', depth: 1))->onConnection('database')->onQueue('s3-pruning'));
        expect(drainS3PruneQueue($queue))->toBe(5)
            ->and($handler)->toHaveCount(0);
    });
});

it('retries publishing without deleting a continuation anchor or exposing a deleted object', function () {
    $this->freezeTime();

    withS3PruneQueue(function (QueueContract $queue): void {
        $key = 'assets/report';
        $handler = mockS3Versioning(
            s3VersioningEnabled(),
            s3HistoryPage(
                [s3HistoryEntry($key, 'first', 90)],
                [s3HistoryEntry($key, 'marker', 45, latest: true)],
                ['NextKeyMarker' => rawurlencode($key), 'NextVersionIdMarker' => 'first'],
            ),
            s3HistoryPage(
                [s3HistoryEntry($key, 'second', 91), s3HistoryEntry($key, 'anchor', 92)],
                next: ['NextKeyMarker' => rawurlencode($key), 'NextVersionIdMarker' => 'anchor'],
            ),
            s3HistoryPage([s3HistoryEntry($key, 'last', 93)]),
            s3VersioningEnabled(),
            function (CommandInterface $command) use ($key): Result {
                expect($command['Delete']['Objects'])->toBe([
                    ['Key' => $key, 'VersionId' => 'first'],
                    ['Key' => $key, 'VersionId' => 'second'],
                ]);

                return new Result(['Deleted' => $command['Delete']['Objects']]);
            },
            s3VersioningEnabled(),
            function (CommandInterface $command) use ($key): Result {
                expect($command['KeyMarker'])->toBe($key)->and($command['VersionIdMarker'])->toBe('anchor');

                return s3HistoryPage([s3HistoryEntry($key, 'last', 93)]);
            },
            s3VersioningEnabled(),
            function (CommandInterface $command) use ($key): Result {
                expect($command['Delete']['Objects'])->toBe([['Key' => $key, 'VersionId' => 'last']]);

                return new Result(['Deleted' => $command['Delete']['Objects']]);
            },
        );

        Bus::dispatch((new PruneS3Versions('archive', 'assets/', apply: true))->onConnection('database')->onQueue('s3-pruning'));
        $root = $queue->pop('s3-pruning');
        $realBus = Bus::getFacadeRoot();
        $interruptedBus = Mockery::mock($realBus);
        $interruptedBus->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue temporarily unavailable.'));
        Bus::swap($interruptedBus);

        try {
            expect(fn () => $root->fire())->toThrow(RuntimeException::class, 'Queue temporarily unavailable.');
        } finally {
            Bus::swap($realBus);
        }

        $root->release(0);
        expect(drainS3PruneQueue($queue))->toBe(2)
            ->and($handler)->toHaveCount(0);
    });
});
