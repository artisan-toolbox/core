<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use RuntimeException;

/** @internal */
final class PruneHandoff
{
    public int $publishedFolders = 0;

    public bool $publishedContinuation = false;

    /** @param list<string> $folders */
    public function __construct(
        public readonly int $generation,
        public readonly string $target,
        public readonly VersionPruneScan $scan,
        public readonly array $folders,
    ) {}

    /** @return array<string, mixed> */
    public function checkpoint(): array
    {
        return [
            'generation' => $this->generation,
            'target' => $this->target,
            'folders' => $this->folders,
            'scan' => $this->scan->checkpointData(),
            'publishedFolders' => $this->publishedFolders,
            'publishedContinuation' => $this->publishedContinuation,
        ];
    }

    public static function restore(mixed $value): ?self
    {
        if ($value === null) {
            return null;
        }

        throw_unless(is_array($value), RuntimeException::class, 'The S3 prune checkpoint is invalid.');
        $generation = $value['generation'] ?? null;
        $target = $value['target'] ?? null;
        $folders = $value['folders'] ?? null;
        $published = $value['publishedFolders'] ?? null;
        $continuation = $value['publishedContinuation'] ?? null;
        throw_if(
            ! is_int($generation) || $generation < 0 || ! is_string($target) || ! is_array($folders) || ! array_is_list($folders)
            || ! is_int($published) || $published < 0 || $published > count($folders) || ! is_bool($continuation),
            RuntimeException::class,
            'The S3 prune checkpoint is invalid.',
        );

        $prefixes = [];
        foreach ($folders as $folder) {
            throw_unless(is_string($folder), RuntimeException::class, 'The S3 prune checkpoint is invalid.');
            $prefixes[] = $folder;
        }

        $handoff = new self($generation, $target, VersionPruneScan::restore($value['scan'] ?? null), $prefixes);
        $handoff->publishedFolders = $published;
        $handoff->publishedContinuation = $continuation;

        return $handoff;
    }
}
