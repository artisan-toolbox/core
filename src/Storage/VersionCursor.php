<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

/** @internal */
final readonly class VersionCursor
{
    public function __construct(
        public string $key,
        public ?string $versionId = null,
    ) {}

    public function matches(?self $other): bool
    {
        return $other !== null && $this->key === $other->key && $this->versionId === $other->versionId;
    }
}
