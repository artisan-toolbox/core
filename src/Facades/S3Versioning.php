<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Facades;

use ArtisanToolbox\Core\Storage\VersionedBucket;
use Illuminate\Support\Facades\Facade;

/**
 * @method static VersionedBucket disk(?string $name = null)
 *
 * @see \ArtisanToolbox\Core\Storage\S3Versioning
 */
final class S3Versioning extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \ArtisanToolbox\Core\Storage\S3Versioning::class;
    }
}
