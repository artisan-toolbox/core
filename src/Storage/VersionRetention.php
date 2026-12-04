<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use DateTimeImmutable;
use Generator;
use UnexpectedValueException;

/** @internal */
final class VersionRetention
{
    public const string TIMESTAMP_FORMAT = 'Y-m-d\\TH:i:s.uP';

    private ?string $key = null;

    private ?DateTimeImmutable $time = null;

    private bool $groupExpired = false;

    private bool $successorExpired = false;

    private int $age = 0;

    private ?ObjectVersion $expiredMarker = null;

    public function __construct(
        private readonly DateTimeImmutable $now,
        private readonly int $editedDays,
        private readonly int $deletedDays,
    ) {}

    public function forPrefix(): self
    {
        return new self($this->now, $this->editedDays, $this->deletedDays);
    }

    /** @return array{now: string, editedDays: int, deletedDays: int, key: ?string, time: ?string, groupExpired: bool, successorExpired: bool} */
    public function checkpoint(): array
    {
        throw_if($this->expiredMarker !== null, UnexpectedValueException::class, 'The S3 retention checkpoint contains an unresolved delete marker.');

        return [
            'now' => $this->now->format(self::TIMESTAMP_FORMAT),
            'editedDays' => $this->editedDays,
            'deletedDays' => $this->deletedDays,
            'key' => $this->key,
            'time' => $this->time?->format(self::TIMESTAMP_FORMAT),
            'groupExpired' => $this->groupExpired,
            'successorExpired' => $this->successorExpired,
        ];
    }

    public static function restore(mixed $checkpoint): self
    {
        throw_unless(is_array($checkpoint), UnexpectedValueException::class, 'The S3 retention checkpoint is invalid.');

        $edited = $checkpoint['editedDays'] ?? null;
        $deleted = $checkpoint['deletedDays'] ?? null;
        $key = $checkpoint['key'] ?? null;
        $time = $checkpoint['time'] ?? null;
        $group = $checkpoint['groupExpired'] ?? null;
        $successor = $checkpoint['successorExpired'] ?? null;

        throw_if(
            ! is_int($edited) || $edited < 1 || ! is_int($deleted) || $deleted < 1
            || ($key !== null && ! is_string($key)) || (($key === null) !== ($time === null))
            || ! is_bool($group) || ! is_bool($successor),
            UnexpectedValueException::class,
            'The S3 retention checkpoint is invalid.',
        );

        $state = new self(self::readTime($checkpoint['now'] ?? null), $edited, $deleted);
        $state->key = $key;
        $state->time = $time === null ? null : self::readTime($time);
        $state->age = $state->time !== null && $state->time <= $state->now ? $state->time->diff($state->now)->days : 0;
        $state->groupExpired = $group;
        $state->successorExpired = $successor;

        return $state;
    }

    public static function readTime(mixed $value): DateTimeImmutable
    {
        $time = is_string($value) ? DateTimeImmutable::createFromFormat(self::TIMESTAMP_FORMAT, $value) : false;
        throw_if($time === false || $time->format(self::TIMESTAMP_FORMAT) !== $value, UnexpectedValueException::class, 'The S3 prune checkpoint has an invalid timestamp.');

        return $time;
    }

    /**
     * @param  Generator<int, ObjectVersion>  $versions
     * @return Generator<int, array{ObjectVersion, bool}>
     */
    public function classify(Generator $versions): Generator
    {
        while ($versions->valid()) {
            $version = $versions->current();
            $versions->next();

            yield from $this->inspect($version, $versions->current());
        }
    }

    /** @return Generator<int, array{ObjectVersion, bool}> */
    public function inspect(ObjectVersion $version, ?ObjectVersion $older, bool $preserve = false): Generator
    {
        $sameGroup = $version->key === $this->key && $version->lastModified == $this->time;

        if (! $sameGroup) {
            $this->successorExpired = $this->key !== $version->key || $this->groupExpired;
            $this->groupExpired = true;
            $this->key = $version->key;
            $this->time = $version->lastModified;
            $this->age = $this->time <= $this->now ? $this->time->diff($this->now)->days : 0;
        }

        // Preserve this event as evidence for older versions, including across partial deletions and retries.
        $ownWindowExpired = $this->age >= ($version->isDeleteMarker ? $this->deletedDays : $this->editedDays);
        $this->groupExpired = $this->groupExpired && $ownWindowExpired;
        $tied = $sameGroup || ($older?->key === $this->key && $older->lastModified == $this->time);

        // The SDK separates versions and markers. Any member of a timestamp tie could be the successor.
        $canExpire = ! $preserve && $version->versionId !== 'null' && $ownWindowExpired;
        $eligible = ! $version->isLatest && $canExpire && $this->successorExpired
            && (! $tied || $this->age >= max($this->editedDays, $this->deletedDays));

        if ($version->isLatest && $version->isDeleteMarker && $canExpire) {
            $this->expiredMarker = $version;
        } else {
            yield [$version, $eligible];

            if (! $eligible) {
                yield from $this->keepCurrentMarker();
            }
        }

        // Removing the current marker can restore the object unless its entire history can be removed first.
        if ($this->expiredMarker !== null && $older?->key !== $this->key) {
            yield [$this->expiredMarker, true];
            $this->expiredMarker = null;
        }
    }

    /** @return Generator<int, array{ObjectVersion, bool}> */
    public function keepCurrentMarker(): Generator
    {
        if ($this->expiredMarker !== null) {
            yield [$this->expiredMarker, false];
            $this->expiredMarker = null;
        }
    }
}
