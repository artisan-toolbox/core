<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

final readonly class VersionSummary
{
    public function __construct(
        public int $versions,
        public int $deleteMarkers,
        public int $bytes,
        public int $latestVersions,
        public int $latestBytes,
    ) {}
}
