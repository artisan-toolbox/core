<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Tests\Fixtures\Enum;

use ArtisanToolbox\Core\Enum\ArrayableEnum;
use ArtisanToolbox\Core\Enum\HasArrayableEnum;

enum NumericStringChoice: string implements ArrayableEnum
{
    use HasArrayableEnum;

    case One = '1';
}
