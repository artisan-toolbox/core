<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

use DateTimeImmutable;

final readonly class ObjectVersion
{
    public function __construct(
        public string $key,
        public string $versionId,
        public DateTimeImmutable $lastModified,
        public bool $isLatest,
        public bool $isDeleteMarker,
        public int $size,
    ) {}
}
