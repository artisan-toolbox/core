<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Enum;

use Closure;
use Collator;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use Locale;
use LogicException;
use RuntimeException;

/** @internal */
final class EnumProjection
{
    /**
     * @param  class-string  $enum
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return list<array<array-key, mixed>>
     */
    public static function arrayable(
        string $enum,
        string $sortKey = 'label',
        ?int $sortFlags = SORT_REGULAR,
        int $direction = SORT_ASC,
        ?array $only = null,
        ?array $except = null,
    ): array {
        throw_unless(is_a($enum, Arrayable::class, true), LogicException::class, $enum.' must implement '.Arrayable::class.'.');

        $items = [];
        foreach (self::filteredCases($enum, $only, $except) as $case) {
            throw_unless($case instanceof Arrayable, LogicException::class, $enum.' must implement '.Arrayable::class.'.');

            $payload = $case->toArray();

            throw_if($sortFlags !== null && (! array_key_exists($sortKey, $payload) || (! is_scalar($payload[$sortKey]) && $payload[$sortKey] !== null)), InvalidArgumentException::class, 'Enum payloads must contain a scalar or null value at sort key '.$sortKey.'.');

            $items[] = $payload;
        }

        return self::sortItems($items, fn (array $payload): mixed => $payload[$sortKey], $sortFlags, $direction);
    }

    /**
     * @param  class-string  $enum
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return list<array{key: int|string, value: string}>
     */
    public static function labeledCases(string $enum, ?int $sortFlags, int $direction, ?array $only, ?array $except): array
    {
        $records = array_map(
            fn (ArrayableEnum $case): array => ['key' => $case->value, 'value' => $case->label()],
            self::filteredCases($enum, $only, $except),
        );

        return self::sortItems($records, fn (array $record): string => $record['value'], $sortFlags, $direction);
    }

    /**
     * @param  class-string  $enum
     * @param  list<int|string>|null  $only
     * @param  list<int|string>|null  $except
     * @return list<ArrayableEnum>
     */
    private static function filteredCases(string $enum, ?array $only, ?array $except): array
    {
        throw_unless(is_a($enum, ArrayableEnum::class, true), LogicException::class, $enum.' must implement '.ArrayableEnum::class.'.');

        $included = array_fill_keys($only ?? [], true);
        $excluded = array_fill_keys($except ?? [], true);

        $cases = [];
        foreach ($enum::cases() as $case) {
            if (($included === [] || isset($included[$case->value])) && ! isset($excluded[$case->value])) {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * @template TItem
     *
     * @param  list<TItem>  $items
     * @param  Closure(TItem): mixed  $value
     * @return list<TItem>
     */
    private static function sortItems(array $items, Closure $value, ?int $sortFlags, int $direction): array
    {
        if ($sortFlags === null) {
            return $items;
        }

        throw_unless(in_array($direction, [SORT_ASC, SORT_DESC], true), InvalidArgumentException::class, 'Invalid enum sort direction.');

        throw_unless(in_array($sortFlags, [SORT_REGULAR, SORT_NUMERIC, SORT_STRING, SORT_LOCALE_STRING, SORT_STRING | SORT_FLAG_CASE, SORT_NATURAL, SORT_NATURAL | SORT_FLAG_CASE], true), InvalidArgumentException::class, 'Invalid enum sort flags.');

        $multiplier = $direction === SORT_DESC ? -1 : 1;
        $collator = null;

        usort($items, function (mixed $left, mixed $right) use ($value, $sortFlags, $multiplier, &$collator): int {
            $left = $value($left);
            $right = $value($right);

            if ($sortFlags === SORT_NUMERIC) {
                return $multiplier * (is_numeric($left) && is_numeric($right) ? $left <=> $right : (float) $left <=> (float) $right);
            }

            if ($sortFlags === SORT_REGULAR && (! is_string($left) || ! is_string($right))) {
                return $multiplier * ($left <=> $right);
            }

            $collator ??= self::createCollator($sortFlags);
            $comparison = $collator->compare((string) $left, (string) $right);

            throw_if($comparison === false, RuntimeException::class, 'Unable to compare enum values using the current locale.');

            return $multiplier * $comparison;
        });

        return $items;
    }

    private static function createCollator(int $sortFlags): Collator
    {
        throw_unless(class_exists(Collator::class), RuntimeException::class, 'Locale-aware enum sorting requires the PHP intl extension.');

        $container = Container::getInstance();
        $locale = $container->bound('config') ? config('app.locale') : null;
        $collator = new Collator(is_string($locale) ? $locale : Locale::getDefault());

        $collator->setStrength(($sortFlags & SORT_FLAG_CASE) !== 0 ? Collator::SECONDARY : Collator::TERTIARY);

        if (in_array($sortFlags, [SORT_NATURAL, SORT_NATURAL | SORT_FLAG_CASE], true)) {
            $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
        }

        return $collator;
    }
}
