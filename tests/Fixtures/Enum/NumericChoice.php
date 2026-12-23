<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Tests\Fixtures\Enum;

use ArtisanToolbox\Core\Enum\ArrayableEnum;
use ArtisanToolbox\Core\Enum\HasArrayableEnum;
use Illuminate\Contracts\Support\Arrayable;

/** @implements Arrayable<string, int|string> */
enum NumericChoice: int implements Arrayable, ArrayableEnum
{
    use HasArrayableEnum;

    case Ten = 10;
    case Two = 2;

    /** @return array{label: string, number: int} */
    public function toArray(): array
    {
        return ['label' => $this->label(), 'number' => $this->value];
    }
}
