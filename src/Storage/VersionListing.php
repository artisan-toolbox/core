<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use Aws\ResultInterface;
use Aws\S3\S3ClientInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use UnexpectedValueException;

/** @internal */
final readonly class VersionListing
{
    /** @param array<string, mixed> $requestOptions */
    public function __construct(
        private S3ClientInterface $client,
        private string $bucket,
        private int $maxKeys = 1000,
        private array $requestOptions = [],
    ) {}

    /** @return Generator<int, ObjectVersion> */
    public function read(string $prefix, bool $prefetch = false): Generator
    {
        $pending = [];
        $previous = null;
        $latestVersionId = null;
        $previousPage = [];
        $cursor = $cycleCheckpoint = null;
        $pageNumber = 0;

        do {
            $result = $this->page($prefix, $cursor);
            $page = $result->versions;
            $seen = [];
            foreach ($page as $version) {
                throw_if(
                    isset($seen[$version->key][$version->versionId]) || isset($previousPage[$version->key][$version->versionId]),
                    UnexpectedValueException::class,
                    'S3 repeated a version in its listing.',
                );
                $seen[$version->key][$version->versionId] = true;

                if ($previous?->key !== $version->key) {
                    throw_if(! $version->isLatest || ($previous !== null && strcmp($previous->key, $version->key) >= 0), UnexpectedValueException::class, 'S3 returned an incomplete or unordered key history.');
                    $latestVersionId = $version->versionId;
                } elseif ($version->isLatest || $version->versionId === $latestVersionId || $version->lastModified > $previous->lastModified) {
                    throw new UnexpectedValueException('S3 returned an unordered version history.');
                }
                $previous = $version;
            }

            if ($result->next !== null) {
                throw_if(
                    $result->next->matches($cycleCheckpoint),
                    UnexpectedValueException::class,
                    'S3 returned a truncated version listing without a valid continuation.',
                );

                $cursor = $result->next;
                $pageNumber++;

                if (($pageNumber & ($pageNumber - 1)) === 0) {
                    $cycleCheckpoint = $cursor;
                }
                $previousPage = $seen;
            }

            // Apply may delete the continuation version only after the next page has arrived.
            if ($prefetch) {
                foreach ($pending as $version) {
                    yield $version;
                }
                $pending = $page;
            } else {
                foreach ($page as $version) {
                    yield $version;
                }
            }
        } while ($result->next !== null);

        foreach ($pending as $version) {
            yield $version;
        }
    }

    public function page(string $prefix, ?VersionCursor $cursor = null, bool $direct = false): VersionPage
    {
        $args = [
            ...$this->requestOptions,
            'Bucket' => $this->bucket,
            'Prefix' => $prefix,
            'MaxKeys' => $this->maxKeys,
            'EncodingType' => 'url',
        ];

        if ($direct) {
            $args['Delimiter'] = '/';
        }

        if ($cursor !== null) {
            $args['KeyMarker'] = $cursor->key;

            if ($cursor->versionId !== null) {
                $args['VersionIdMarker'] = $cursor->versionId;
            }
        }

        $result = $this->client->listObjectVersions($args);
        $versions = $this->parsePage($result, $prefix);
        $folders = $this->parseFolders($result, $prefix, $cursor, $direct);

        foreach ($versions as $version) {
            $order = $cursor === null ? 1 : strcmp($version->key, $cursor->key);
            throw_if(
                ($direct && str_contains(substr($version->key, strlen($prefix)), '/'))
                || $order < 0
                || ($order === 0 && ($cursor->versionId === null || $version->versionId === $cursor->versionId)),
                UnexpectedValueException::class,
                'S3 returned a version outside the requested level or cursor.',
            );
        }

        $next = null;

        if ($result['IsTruncated']) {
            $key = $this->decodeKey($result['NextKeyMarker']);
            $id = $result['NextVersionIdMarker'];
            throw_if(
                ($versions === [] && $folders === []) || ! str_starts_with($key, $prefix)
                || (! $direct && (! is_string($id) || $id === '')) || ($id !== null && ! is_string($id)),
                UnexpectedValueException::class,
                'S3 returned a truncated version listing without a valid continuation.',
            );
            $next = new VersionCursor($key, $id === '' ? null : $id);
            throw_if(
                $next->matches($cursor) || ($cursor !== null && strcmp($next->key, $cursor->key) < 0),
                UnexpectedValueException::class,
                'S3 returned a non-advancing version cursor.',
            );
        }

        $page = new VersionPage($versions, $folders, $next);
        $lastKey = $page->lastKey();
        throw_if(
            $next !== null && $lastKey !== null && strcmp($next->key, $lastKey) < 0,
            UnexpectedValueException::class,
            'S3 returned a version cursor behind its page.',
        );

        return $page;
    }

    /** @return list<string> */
    private function parseFolders(ResultInterface $result, string $prefix, ?VersionCursor $cursor, bool $direct): array
    {
        $groups = $result['CommonPrefixes'] ?? [];
        throw_if(! is_array($groups) || (! $direct && $groups !== []), UnexpectedValueException::class, 'S3 returned unexpected folder prefixes.');

        $folders = [];
        foreach ($groups as $group) {
            throw_unless(is_array($group), UnexpectedValueException::class, 'S3 returned an invalid folder prefix.');
            $folder = $this->decodeKey($group['Prefix'] ?? null);
            throw_if(
                ! str_starts_with($folder, $prefix) || $folder === $prefix || ! str_ends_with($folder, '/')
                || substr_count(substr($folder, strlen($prefix)), '/') !== 1
                || ($cursor !== null && strcmp($folder, $cursor->key) <= 0)
                || isset($folders[$folder]),
                UnexpectedValueException::class,
                'S3 returned a folder outside the requested level or cursor.',
            );
            $folders[$folder] = true;
        }

        $folders = array_keys($folders);
        sort($folders, SORT_STRING);

        return $folders;
    }

    /** @return list<ObjectVersion> */
    private function parsePage(ResultInterface $result, string $prefix): array
    {
        throw_if(
            $result['EncodingType'] !== 'url' || ! is_bool($result['IsTruncated']),
            UnexpectedValueException::class,
            'S3 returned an incomplete or unencoded version listing.',
        );

        $page = [];
        foreach (['Versions', 'DeleteMarkers'] as $field) {
            $entries = $result[$field] ?? [];
            throw_unless(is_array($entries), UnexpectedValueException::class, "Invalid S3 listing field [{$field}].");

            $previous = null;
            foreach ($entries as $entry) {
                $version = $this->parse($entry, $field === 'DeleteMarkers', $prefix);
                throw_if(
                    $previous?->key === $version->key && $version->lastModified > $previous->lastModified,
                    UnexpectedValueException::class,
                    'S3 returned an unordered version history.',
                );
                $page[] = $version;
                $previous = $version;
            }
        }

        usort($page, static fn (ObjectVersion $a, ObjectVersion $b): int => strcmp($a->key, $b->key)
            ?: $b->lastModified <=> $a->lastModified
            ?: $b->isLatest <=> $a->isLatest);

        return $page;
    }

    private function parse(mixed $entry, bool $marker, string $prefix): ObjectVersion
    {
        throw_unless(is_array($entry), UnexpectedValueException::class, 'S3 returned an invalid version entry.');

        $key = $this->decodeKey($entry['Key'] ?? null);
        $id = $entry['VersionId'] ?? null;
        $time = $entry['LastModified'] ?? null;
        $latest = $entry['IsLatest'] ?? null;
        $size = $marker ? 0 : ($entry['Size'] ?? null);

        // The SDK may deserialize S3's XML long as a decimal string.
        if (is_string($size) && (string) (int) $size === $size) {
            $size = (int) $size;
        }

        throw_if(! str_starts_with($key, $prefix) || ! is_string($id) || $id === '' || ! $time instanceof DateTimeInterface
            || ! is_bool($latest) || ! is_int($size) || $size < 0, UnexpectedValueException::class, 'S3 returned an incomplete version or a key outside the requested prefix.');

        return new ObjectVersion($key, $id, DateTimeImmutable::createFromInterface($time), $latest, $marker, $size);
    }

    private function decodeKey(mixed $encoded): string
    {
        throw_if(! is_string($encoded) || $encoded === '' || preg_match('/%(?![a-fA-F0-9]{2})/', $encoded) === 1, UnexpectedValueException::class, 'S3 returned an invalid URL-encoded key.');

        return rawurldecode($encoded);
    }
}
