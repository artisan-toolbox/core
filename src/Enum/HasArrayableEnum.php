<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Enum;

use ArtisanToolbox\Core\Support\KeyValue;
use Illuminate\Support\Collection;

/** @phpstan-require-implements ArrayableEnum */
trait HasArrayableEnum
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
    ): array {
        $result = [];
        foreach (EnumProjection::labeledCases(self::class, $sortFlags, $direction, $only, $except) as $record) {
            $result[$record['key']] = $record['value'];
        }

        return $result;
    }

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
    ): Collection {
        KeyValue::validateNames($keyName, $valueName);

        return collect(EnumProjection::labeledCases(self::class, $sortFlags, $direction, $only, $except))
            ->map(fn (array $record): array => KeyValue::pair($record['key'], $record['value'], $keyName, $valueName));
    }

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
    ): array {
        return EnumProjection::arrayable(self::class, $sortKey, $sortFlags, $direction, $only, $except);
    }

    public function label(): string
    {
        return (string) $this->value;
    }
}
