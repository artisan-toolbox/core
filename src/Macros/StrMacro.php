<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Macros;

use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use InvalidArgumentException;

/** @internal */
final class StrMacro
{
    public static function register(): void
    {
        if (! method_exists(Str::class, 'applyMask') && ! Str::hasMacro('applyMask')) {
            Str::macro('applyMask', [self::class, 'applyMask']);
        }

        if (! method_exists(Stringable::class, 'applyMask') && ! Stringable::hasMacro('applyMask')) {
            Stringable::macro('applyMask', function (string $mask): Stringable {
                return StrMacro::format('applyMask', $this->value(), $mask);
            });
        }

        if (! method_exists(Str::class, 'personalName') && ! Str::hasMacro('personalName')) {
            Str::macro('personalName', [self::class, 'personalName']);
        }

        if (! method_exists(Stringable::class, 'personalName') && ! Stringable::hasMacro('personalName')) {
            Stringable::macro('personalName', function (): Stringable {
                return StrMacro::format('personalName', $this->value());
            });
        }
    }

    public static function applyMask(string $input, string $mask): string
    {
        $characters = self::characters($input);
        $position = 0;
        $length = count($characters);
        $result = '';
        $escaped = false;

        foreach (self::characters($mask) as $symbol) {
            if ($escaped) {
                $result .= $symbol;
                $escaped = false;

                continue;
            }

            if ($symbol === '\\') {
                $escaped = true;

                continue;
            }

            if ($position >= $length) {
                break;
            }

            $pattern = match ($symbol) {
                '0' => '/\A[0-9]\z/',
                'A' => '/\A(?:\p{L}\p{M}*|[0-9])\z/u',
                'S' => '/\A\p{L}\p{M}*\z/u',
                default => null,
            };

            if ($pattern === null) {
                $result .= $symbol;

                continue;
            }

            while ($position < $length) {
                $character = $characters[$position++];

                if (preg_match($pattern, $character) === 1) {
                    $result .= $character;

                    break;
                }
            }
        }

        return $result;
    }

    public static function personalName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $words = preg_split('/[\s\p{Z}]+/u', $name, flags: PREG_SPLIT_NO_EMPTY);

        throw_if($words === false, InvalidArgumentException::class, 'The name must be valid UTF-8.');

        $particles = [
            'da', 'de', 'di', 'do', 'du',
            'das', 'des', 'dis', 'dos', 'dus',
            'a', 'e', 'i', 'o', 'u',
            'as', 'es', 'is', 'os', 'us',
            'd’',
        ];

        foreach ($words as &$word) {
            $word = mb_strtolower($word);

            if (! in_array($word, $particles, true)) {
                $word = mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1);
            }
        }

        return implode(' ', $words);
    }

    public static function format(string $method, string ...$arguments): Stringable
    {
        return new Stringable(Str::$method(...$arguments));
    }

    /** @return list<string> */
    private static function characters(string $value): array
    {
        throw_if(preg_match_all('/\X/u', $value, $matches) === false, InvalidArgumentException::class, 'The mask and input must be valid UTF-8.');

        return $matches[0];
    }
}
