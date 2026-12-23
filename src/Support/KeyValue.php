<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Support;

use InvalidArgumentException;

/** @internal */
final class KeyValue
{
    public static function validateNames(string $keyName, string $valueName): void
    {
        throw_if($keyName === $valueName, InvalidArgumentException::class, 'The key and value field names must be different.');
    }

    /**
     * @template TKey
     * @template TValue
     *
     * @param  TKey  $key
     * @param  TValue  $value
     * @return array<string, TKey|TValue>
     */
    public static function pair(mixed $key, mixed $value, string $keyName, string $valueName): array
    {
        return [$keyName => $key, $valueName => $value];
    }
}
