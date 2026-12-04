<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use Closure;
use DateTimeImmutable;
use Generator;
use UnexpectedValueException;

/** @internal */
final class VersionPruneScan
{
    private ?VersionCursor $cursor = null;

    private ?string $previousKey = null;

    private ?DateTimeImmutable $previousTime = null;

    private ?string $latestVersionId = null;

    public function __construct(private VersionRetention $retention) {}

    public function __clone(): void
    {
        $this->retention = clone $this->retention;
    }

    public function hasMore(): bool
    {
        return $this->cursor !== null;
    }

    public function forChild(): self
    {
        return new self($this->retention->forPrefix());
    }

    /** @return array<string, mixed> */
    public function checkpointData(): array
    {
        return [
            'retention' => $this->retention->checkpoint(),
            'keyMarker' => $this->cursor?->key,
            'versionMarker' => $this->cursor?->versionId,
            'previousKey' => $this->previousKey,
            'previousTime' => $this->previousTime?->format(VersionRetention::TIMESTAMP_FORMAT),
            'latestVersionId' => $this->latestVersionId,
        ];
    }

    public static function restore(mixed $checkpoint): self
    {
        throw_unless(is_array($checkpoint), UnexpectedValueException::class, 'The S3 prune scan checkpoint is invalid.');

        $key = $checkpoint['keyMarker'] ?? null;
        $version = $checkpoint['versionMarker'] ?? null;
        $previous = $checkpoint['previousKey'] ?? null;
        $time = $checkpoint['previousTime'] ?? null;
        $latest = $checkpoint['latestVersionId'] ?? null;
        throw_if(
            ($key !== null && ! is_string($key)) || ($version !== null && (! is_string($version) || $key === null))
            || ($previous !== null && ! is_string($previous)) || (($previous === null) !== ($time === null))
            || ($previous === null ? $latest !== null : ! is_string($latest)),
            UnexpectedValueException::class,
            'The S3 prune scan checkpoint is invalid.',
        );

        $scan = new self(VersionRetention::restore($checkpoint['retention'] ?? null));
        $scan->cursor = $key === null ? null : new VersionCursor($key, $version);
        $scan->previousKey = $previous;
        $scan->previousTime = $time === null ? null : VersionRetention::readTime($time);
        $scan->latestVersionId = $latest;

        return $scan;
    }

    /**
     * @param  Closure(string): void  $onFolder
     * @return Generator<int, array{ObjectVersion, bool}>
     */
    public function read(VersionListing $listing, string $prefix, bool $direct, int $pageLimit, Closure $onFolder): Generator
    {
        $page = $listing->page($prefix, $this->cursor, $direct);
        $checkpoint = $this->cursor;
        $pagesRead = 0;

        do {
            $pagesRead++;
            $next = $page->next;
            throw_if($next?->matches($checkpoint) === true, UnexpectedValueException::class, 'S3 repeated a version cursor.');

            if (($pagesRead & ($pagesRead - 1)) === 0) {
                $checkpoint = $next;
            }

            $following = $next === null ? null : $listing->page($prefix, $next, $direct);
            $followingVersion = $following?->versions[0] ?? null;
            $pause = $pagesRead === $pageLimit && $next !== null;
            $lastKey = $page->lastKey();
            $splitHistory = $pause && $followingVersion !== null && $followingVersion->key === $lastKey;
            $continuation = $pause ? $this->checkpoint($page, $splitHistory) : null;

            if ($continuation !== null) {
                $this->cursor = $continuation;
            }

            $seen = [];
            foreach ($page->versions as $index => $version) {
                throw_if(isset($seen[$version->key][$version->versionId]), UnexpectedValueException::class, 'S3 repeated a version in its listing.');
                $seen[$version->key][$version->versionId] = true;
                $this->validateHistory($version);

                $older = $page->versions[$index + 1] ?? $followingVersion;
                $preserve = $continuation !== null && $continuation->key === $version->key && $continuation->versionId === $version->versionId;

                yield from $this->retention->inspect($version, $older, $preserve);
            }

            if ($splitHistory) {
                yield from $this->retention->keepCurrentMarker();
            }

            foreach ($page->folders as $folder) {
                $onFolder($folder);
            }

            if ($pause) {
                return;
            }

            $page = $following;
        } while ($page !== null);

        $this->cursor = null;
    }

    private function checkpoint(VersionPage $page, bool $splitHistory): VersionCursor
    {
        $lastKey = $page->lastKey();

        throw_if($lastKey === null, UnexpectedValueException::class, 'Cannot continue an empty S3 version page.');

        if (! $splitHistory) {
            return new VersionCursor($lastKey);
        }

        $next = $page->next;
        throw_if($next === null || $next->key !== $lastKey || $next->versionId === null, UnexpectedValueException::class, 'Cannot continue an incomplete S3 version history.');

        return $next;
    }

    private function validateHistory(ObjectVersion $version): void
    {
        if ($this->previousKey !== $version->key) {
            throw_if(! $version->isLatest || ($this->previousKey !== null && strcmp($this->previousKey, $version->key) >= 0), UnexpectedValueException::class, 'S3 returned an incomplete or unordered key history.');
            $this->latestVersionId = $version->versionId;
        } else {
            throw_if($version->isLatest || $version->versionId === $this->latestVersionId || $version->lastModified > $this->previousTime, UnexpectedValueException::class, 'S3 returned an unordered version history.');
        }

        $this->previousKey = $version->key;
        $this->previousTime = $version->lastModified;
    }
}
