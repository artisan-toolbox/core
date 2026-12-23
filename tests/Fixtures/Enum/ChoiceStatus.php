<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Tests\Fixtures\Enum;

use ArtisanToolbox\Core\Enum\ArrayableEnum;
use ArtisanToolbox\Core\Enum\HasArrayableEnum;

enum ChoiceStatus: string implements ArrayableEnum
{
    use HasArrayableEnum;

    case Pending = 'pending';
    case Closed = 'closed';
    case Active = 'active';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Closed => 'Closed',
            self::Active => 'Active',
        };
    }
}
