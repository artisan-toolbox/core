<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Macros\NumberMacro;
use BcMath\Number as BcNumber;
use Illuminate\Support\Number;

it('spells currency with accurate cents and a single sign', function () {
    expect(Number::spellCurrency(1, 'USD', 'en'))->toBe('one dollar')
        ->and(Number::spellCurrency(1.13, 'USD', 'en'))->toBe('one dollar and thirteen cents')
        ->and(Number::spellCurrency(1.995, 'USD', 'en'))->toBe('two dollars')
        ->and(Number::spellCurrency(-1.01, 'USD', 'en'))->toBe('minus one dollar and one cent')
        ->and(Number::spellCurrency(-0.43, 'USD', 'en'))->toBe('minus zero dollars and forty-three cents')
        ->and(Number::spellCurrency(-0.001, 'USD', 'en'))->toBe('zero dollars')
        ->and(Number::spellCurrency(1, 'xyz', 'en'))->toBe('one XYZ')
        ->and(Number::spellCurrency(12.20, 'USD', 'en'))->toBe('twelve dollars and twenty cents')
        ->and(Number::spellCurrency(1.25, 'BRL', 'pt_BR'))->toBe('um real e vinte e cinco centavos');
});

it('uses the same requested locale for the currency and number words', function () {
    app()->setLocale('en');
    expect(Number::spellCurrency(2.43, 'BRL', 'pt_BR'))->toBe('dois reais e quarenta e três centavos')
        ->and(Number::spellCurrency(2.43, 'BRL', 'pt-BR'))->toBe('dois reais e quarenta e três centavos');

    Number::withLocale('pt_BR', function (): void {
        Number::withCurrency('BRL', function (): void {
            expect(Number::spellCurrency(1.01))->toBe('um real e um centavo');
        });
    });
});

it('spells Spanish currency with masculine number forms and localized labels', function (string $locale) {
    expect(Number::spellCurrency(1.01, 'EUR', $locale))->toBe('un euro y un centavo')
        ->and(Number::spellCurrency(21.25, 'USD', $locale))->toBe('veintiún dólares y veinticinco centavos')
        ->and(Number::spellCurrency(31, 'JPY', $locale))->toBe('treinta y un yenes')
        ->and(Number::spellCurrency(-0.01, 'BRL', $locale))->toBe('menos cero reales brasileños y un centavo')
        ->and(Number::spellCurrency(1, 'AUD', $locale))->toBe('un dólar australiano')
        ->and(Number::spellCurrency(2, 'CAD', $locale))->toBe('dos dólares canadienses');
})->with(['es', 'es_ES', 'es-MX']);

it('rounds a value to its nearest multiple with the selected mode', function (RoundingMode $mode, string $positive, string $negative) {
    expect(Number::roundAsMultipleOf(1.025, 0.01, $mode))->toBeInstanceOf(BcNumber::class)
        ->and(Number::roundAsMultipleOf(1.025, 0.01, $mode)->value)->toBe($positive)
        ->and(Number::roundAsMultipleOf(-1.025, 0.01, $mode)->value)->toBe($negative);
})->with([
    [RoundingMode::HalfAwayFromZero, '1.03', '-1.03'],
    [RoundingMode::HalfTowardsZero, '1.02', '-1.02'],
    [RoundingMode::HalfEven, '1.02', '-1.02'],
    [RoundingMode::HalfOdd, '1.03', '-1.03'],
    [RoundingMode::TowardsZero, '1.02', '-1.02'],
    [RoundingMode::AwayFromZero, '1.03', '-1.03'],
    [RoundingMode::NegativeInfinity, '1.02', '-1.03'],
    [RoundingMode::PositiveInfinity, '1.03', '-1.02'],
]);

it('preserves precise decimal remainders and supports very small float steps', function () {
    expect(Number::roundAsMultipleOf('1.024999999999999999999999999999', '0.01', RoundingMode::HalfAwayFromZero)->value)->toBe('1.02')
        ->and(Number::roundAsMultipleOf('1.025000000000000000000000000001', '0.01', RoundingMode::HalfTowardsZero)->value)->toBe('1.03')
        ->and(Number::roundAsMultipleOf(0.00000000005, 0.0000000001, RoundingMode::HalfAwayFromZero)->value)->toBe('0.0000000001')
        ->and(Number::roundAsMultipleOf('9007199254740993.50', '1', RoundingMode::HalfEven)->value)->toBe('9007199254740994')
        ->and(Number::roundAsMultipleOf(new BcNumber('0.00'), '0.01', RoundingMode::AwayFromZero)->value)->toBe('0.00');
});

it('clamps rounded results to valid bounds', function () {
    expect(Number::roundAsMultipleOf(0.001, 0.01, RoundingMode::HalfAwayFromZero, 0.01)->value)->toBe('0.01')
        ->and(Number::roundAsMultipleOf(20, 0.01, RoundingMode::PositiveInfinity, max: 10)->value)->toBe('10')
        ->and(Number::roundAsMultipleOf(1.5, 1, RoundingMode::HalfAwayFromZero, max: '1.75')->value)->toBe('1.75')
        ->and(Number::roundAsMultipleOf('17', '5', RoundingMode::HalfEven)->value)->toBe('15')
        ->and(Number::roundAsMultipleOf('20', '5', RoundingMode::HalfEven, max: '10')->value)->toBe('10');
});

it('rejects invalid steps, bounds, and non finite numbers', function () {
    expect(fn () => Number::roundAsMultipleOf(1, 0, RoundingMode::TowardsZero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Number::roundAsMultipleOf(1, -1, RoundingMode::TowardsZero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Number::roundAsMultipleOf(1, 1, RoundingMode::TowardsZero, 2, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Number::roundAsMultipleOf(INF, 1, RoundingMode::TowardsZero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Number::roundAsMultipleOf('1e3', 1, RoundingMode::TowardsZero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Number::spellCurrency(NAN))->toThrow(InvalidArgumentException::class);
});

it('preserves an existing number macro on registration', function () {
    Number::macro('spellCurrency', fn (): string => 'application-defined');

    try {
        NumberMacro::register();
        expect(Number::spellCurrency(1))->toBe('application-defined');
    } finally {
        Number::macro('spellCurrency', [NumberMacro::class, 'spellCurrency']);
    }
});
