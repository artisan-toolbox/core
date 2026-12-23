<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Macros;

use BcMath\Number as BcNumber;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Number;
use InvalidArgumentException;
use NumberFormatter;
use RoundingMode;
use RuntimeException;

/** @internal */
final class NumberMacro
{
    public static function register(): void
    {
        if (! method_exists(Number::class, 'spellCurrency') && ! Number::hasMacro('spellCurrency')) {
            Number::macro('spellCurrency', [self::class, 'spellCurrency']);
        }

        if (! method_exists(Number::class, 'roundAsMultipleOf') && ! Number::hasMacro('roundAsMultipleOf')) {
            Number::macro('roundAsMultipleOf', [self::class, 'roundAsMultipleOf']);
        }
    }

    public static function spellCurrency(int|float $number, ?string $in = null, ?string $locale = null): string
    {
        throw_if(is_float($number) && (! is_finite($number) || abs($number) >= PHP_INT_MAX), InvalidArgumentException::class, 'The currency amount must be a finite number within the integer range.');

        $locale ??= Number::defaultLocale();
        $currency = strtoupper($in ?? Number::defaultCurrency());

        if (is_int($number)) {
            $whole = $number;
            $cents = 0;
        } else {
            [$major, $minor] = explode('.', number_format($number, 2, '.', ''));
            $whole = (int) $major;
            $cents = (int) $minor;
        }

        $form = abs($whole) === 1 ? 'singular' : 'plural';
        $parts = [];

        if ($whole === 0 && $number < 0 && $cents !== 0) {
            $parts[] = self::translation('minus', $locale, 'minus');
        }

        $parts[] = self::spell($whole, $locale);
        $parts[] = self::translation("currencies.{$currency}.{$form}", $locale, $currency);

        if ($cents !== 0) {
            $parts[] = self::translation('and', $locale, 'and');
            $parts[] = self::spell($cents, $locale);
            $unit = $cents === 1 ? 'cent' : 'cents';
            $parts[] = self::translation($unit, $locale, $unit);
        }

        return implode(' ', $parts);
    }

    public static function roundAsMultipleOf(
        int|float|string|BcNumber $value,
        int|float|string|BcNumber $step,
        RoundingMode $roundMode,
        int|float|string|BcNumber|null $min = null,
        int|float|string|BcNumber|null $max = null,
    ): BcNumber {
        throw_unless(class_exists(BcNumber::class), RuntimeException::class, 'The BCMath PHP extension is required to round a number as a multiple.');

        $value = self::decimal($value);
        $step = self::decimal($step);
        $min = $min === null ? null : self::decimal($min);
        $max = $max === null ? null : self::decimal($max);

        throw_if($step->compare(0) <= 0, InvalidArgumentException::class, 'The rounding step must be greater than zero.');

        throw_if($min !== null && $max !== null && $min->compare($max) > 0, InvalidArgumentException::class, 'The minimum must not exceed the maximum.');

        [$quotient, $remainder] = $value->divmod($step);
        $sign = $remainder->compare(0) <=> 0;

        if ($sign !== 0) {
            // Rounding to an integer only needs to know which side of the halfway point the remainder falls on.
            $fraction = match ($remainder->mul(2 * $sign)->compare($step) <=> 0) {
                -1 => '0.25',
                0 => '0.5',
                1 => '0.75',
            };

            $quotient = $quotient->add($sign < 0 ? '-'.$fraction : $fraction)->round(0, $roundMode);
        }

        $rounded = $quotient->mul($step);

        return match (true) {
            $min !== null && $rounded->compare($min) < 0 => $min,
            $max !== null && $rounded->compare($max) > 0 => $max,
            default => $rounded,
        };
    }

    private static function spell(int $number, string $locale): string
    {
        if (class_exists(NumberFormatter::class) && preg_match('/\Aes(?:[\-_]|\z)/i', $locale) === 1) {
            $formatter = new NumberFormatter($locale, NumberFormatter::SPELLOUT);

            throw_unless($formatter->setTextAttribute(NumberFormatter::DEFAULT_RULESET, '%spellout-cardinal-masculine'), RuntimeException::class, 'Unable to select the Spanish currency spelling rules.');

            $spelled = $formatter->format($number);
        } else {
            $spelled = Number::spell($number, $locale);
        }

        throw_if($spelled === false, RuntimeException::class, 'Unable to spell the currency amount for the requested locale.');

        return $spelled;
    }

    private static function translation(string $key, string $locale, string $fallback): string
    {
        $key = 'core::number.'.$key;
        $normalizedLocale = str_replace('-', '_', $locale);
        $language = explode('_', $normalizedLocale)[0];
        $locales = array_unique([$locale, $normalizedLocale, $language, $language === 'pt' ? 'pt_BR' : 'en', 'en']);

        foreach ($locales as $candidate) {
            $translation = Lang::get($key, [], $candidate, false);

            if (is_string($translation) && $translation !== $key) {
                return $translation;
            }
        }

        return $fallback;
    }

    private static function decimal(int|float|string|BcNumber $number): BcNumber
    {
        if ($number instanceof BcNumber) {
            return $number;
        }

        if (is_float($number)) {
            $number = self::floatToDecimal($number);
        }

        throw_if(is_string($number) && (! is_numeric($number) || strpbrk($number, 'eE') !== false || trim($number) !== $number), InvalidArgumentException::class, 'The number must be a decimal string without scientific notation or surrounding whitespace.');

        return new BcNumber($number);
    }

    private static function floatToDecimal(float $number): string
    {
        throw_unless(is_finite($number), InvalidArgumentException::class, 'The number must be finite.');

        $decimal = strtolower(json_encode($number, JSON_THROW_ON_ERROR));

        if (str_contains($decimal, 'e')) {
            [$mantissa, $exponent] = explode('e', $decimal);
            $negative = str_starts_with($mantissa, '-');
            [$whole, $fraction] = array_pad(explode('.', ltrim($mantissa, '-')), 2, '');
            $digits = $whole.$fraction;
            $point = strlen($whole) + (int) $exponent;

            $decimal = match (true) {
                $point <= 0 => '0.'.str_repeat('0', -$point).$digits,
                $point >= strlen($digits) => str_pad($digits, $point, '0'),
                default => substr($digits, 0, $point).'.'.substr($digits, $point),
            };

            $decimal = ($negative ? '-' : '').$decimal;
        }

        if (str_contains($decimal, '.')) {
            $decimal = rtrim(rtrim($decimal, '0'), '.');
        }

        return $decimal;
    }
}
