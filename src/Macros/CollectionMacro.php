<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Macros;

use ArtisanToolbox\Core\Support\KeyValue;
use Illuminate\Support\Collection;

final class CollectionMacro
{
    public static function register(): void
    {
        if (! method_exists(Collection::class, 'toKeyValueFromArray') && ! Collection::hasMacro('toKeyValueFromArray')) {
            Collection::macro('toKeyValueFromArray', function (string $keyName = 'key', string $valueName = 'value'): Collection {
                KeyValue::validateNames($keyName, $valueName);

                return $this->map(fn (mixed $item, mixed $key): array => KeyValue::pair($key, $item, $keyName, $valueName))->values();
            });
        }

        if (! method_exists(Collection::class, 'toKeyValueFromObject') && ! Collection::hasMacro('toKeyValueFromObject')) {
            Collection::macro('toKeyValueFromObject', function (
                string $key,
                string $value,
                string $keyName = 'key',
                string $valueName = 'value',
                array $keysToPreserve = [],
            ): Collection {
                KeyValue::validateNames($keyName, $valueName);

                return $this->map(function (object $item) use ($key, $value, $keyName, $valueName, $keysToPreserve): array {
                    $record = [];
                    foreach ($keysToPreserve as $alias => $property) {
                        $record[is_string($alias) ? $alias : $property] = data_get($item, $property);
                    }

                    return array_replace($record, KeyValue::pair(data_get($item, $key), data_get($item, $value), $keyName, $valueName));
                });
            });
        }
    }
}
