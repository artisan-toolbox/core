<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

final readonly class RetentionReport
{
    public function __construct(
        public int $scanned,
        public int $eligible,
        public int $deleted,
    ) {}
}
