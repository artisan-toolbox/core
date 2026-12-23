<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Macros\StrMacro;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;

it('applies masks on Laravel strings and skips mismatching characters', function () {
    expect(Str::applyMask('12ABCa2c123B4', 'SSS AAA 0000'))->toBe('ABC a2c 1234')
        ->and(Str::applyMask(' 12ABCa2c123B4', '\0\A\S SSS AAA 0000'))->toBe('0AS ABC a2c 1234')
        ->and(Str::applyMask(' 12', '0000'))->toBe('12')
        ->and(Str::applyMask('1', '0\\A'))->toBe('1A')
        ->and(Str::applyMask('12', '00-00'))->toBe('12')
        ->and(str('12ABCa2c123B4')->applyMask('SSS AAA 0000'))->toBeInstanceOf(Stringable::class)
        ->and(str('12ABCa2c123B4')->applyMask('SSS AAA 0000')->value())->toBe('ABC a2c 1234')
        ->and(str('12345')->applyMask('000-00')->value())->toBe('123-45')
        ->and(Str::applyMask('123', '\\0 000'))->toBe('0 123');
});

it('preserves Unicode letters and composed accents when applying masks', function () {
    expect(Str::applyMask('9Áç7', 'SS-0'))->toBe('Áç-7')
        ->and(Str::applyMask("e\u{0301}1", 'S0'))->toBe("e\u{0301}1")
        ->and(Str::applyMask('a١2', 'A0'))->toBe('a2');
});

it('normalizes spacing and capitalizes personal names without capitalizing Portuguese particles', function () {
    expect(Str::personalName("  ÁLVARO\tDE\n CARVALHO  "))->toBe('Álvaro de Carvalho')
        ->and(Str::personalName('luiz ap. de carvalho'))->toBe('Luiz Ap. de Carvalho')
        ->and(Str::personalName(''))->toBe('')
        ->and(Str::personalName(null))->toBeNull()
        ->and(str('JOÃO DA SILVA')->personalName())->toBeInstanceOf(Stringable::class)
        ->and(str('JOÃO DA SILVA')->personalName()->value())->toBe('João da Silva')
        ->and(Str::personalName('ANA MARIA DE SOUZA'))->toBe('Ana Maria de Souza')
        ->and(str('  JÓSE   DA SILVA  ')->personalName()->value())->toBe('Jóse da Silva')
        ->and(str(null)->personalName()->value())->toBe('');
});

it('preserves an application string macro and delegates fluent formatting to it', function () {
    Str::macro('applyMask', fn (): string => 'application-defined');

    try {
        StrMacro::register();
        expect(Str::applyMask('123', '000'))->toBe('application-defined')
            ->and(str('123')->applyMask('000')->value())->toBe('application-defined');
    } finally {
        Str::macro('applyMask', [StrMacro::class, 'applyMask']);
    }
});

it('rejects malformed UTF-8 inputs for string formatting', function () {
    expect(fn () => Str::applyMask("\xff", 'S'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Str::personalName("\xff"))->toThrow(InvalidArgumentException::class);
});
