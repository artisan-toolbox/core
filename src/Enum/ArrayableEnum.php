<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Enum;

use BackedEnum;
use Illuminate\Support\Collection;

interface ArrayableEnum extends BackedEnum
{
    /**
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return array<array-key, string>
     */
    public static function toEnumArray(
        ?int $sortFlags = null,
        int $direction = SORT_ASC,
        ?array $only = null,
        ?array $except = null,
    ): array;

    /**
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return Collection<int, array<string, int|string>>
     */
    public static function toKeyValue(
        string $keyName = 'key',
        string $valueName = 'value',
        ?int $sortFlags = SORT_REGULAR,
        int $direction = SORT_ASC,
        ?array $only = null,
        ?array $except = null,
    ): Collection;

    /**
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return list<array<array-key, mixed>>
     */
    public static function toEnumArrayable(
        string $sortKey = 'label',
        ?int $sortFlags = SORT_REGULAR,
        int $direction = SORT_ASC,
        ?array $only = null,
        ?array $except = null,
    ): array;

    public function label(): string;
}
