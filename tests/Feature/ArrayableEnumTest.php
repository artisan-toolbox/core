<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Tests\Fixtures\Enum\AccentedChoice;
use ArtisanToolbox\Core\Tests\Fixtures\Enum\ChoiceStatus;
use ArtisanToolbox\Core\Tests\Fixtures\Enum\LargeNumericChoice;
use ArtisanToolbox\Core\Tests\Fixtures\Enum\NumericChoice;
use ArtisanToolbox\Core\Tests\Fixtures\Enum\NumericStringChoice;

it('projects backed enum labels and applies filters and ordering', function () {
    expect(ChoiceStatus::toEnumArray())->toBe([
        'pending' => 'Pending',
        'closed' => 'Closed',
        'active' => 'Active',
    ])->and(ChoiceStatus::toEnumArray(
        sortFlags: SORT_REGULAR,
        direction: SORT_DESC,
        only: ['active', 'pending', 'closed'],
        except: ['closed'],
    ))->toBe([
        'pending' => 'Pending',
        'active' => 'Active',
    ])->and(ChoiceStatus::toEnumArray(only: []))->toBe(ChoiceStatus::toEnumArray());
});

it('returns enum key value records and supports custom field names', function () {
    expect(ChoiceStatus::toKeyValue()->all())->toBe([
        ['key' => 'active', 'value' => 'Active'],
        ['key' => 'closed', 'value' => 'Closed'],
        ['key' => 'pending', 'value' => 'Pending'],
    ])->and(ChoiceStatus::toKeyValue('value', 'label', sortFlags: null, only: ['pending', 'active'])->all())->toBe([
        ['value' => 'pending', 'label' => 'Pending'],
        ['value' => 'active', 'label' => 'Active'],
    ])->and(NumericChoice::toKeyValue(sortFlags: SORT_NUMERIC)->all())->toBe([
        ['key' => 2, 'value' => '2'],
        ['key' => 10, 'value' => '10'],
    ])->and(NumericStringChoice::toKeyValue(sortFlags: null)->all())->toBe([
        ['key' => '1', 'value' => '1'],
    ]);
});

it('sorts labels naturally and sorts Arrayable payloads by their selected key', function () {
    expect(NumericChoice::toKeyValue(sortFlags: SORT_NATURAL)->pluck('key')->all())->toBe([2, 10])
        ->and(NumericChoice::toEnumArrayable('number', SORT_NUMERIC))->toBe([
            ['label' => '2', 'number' => 2],
            ['label' => '10', 'number' => 10],
        ])->and(NumericChoice::toEnumArrayable(sortFlags: null))->toBe([
            ['label' => '10', 'number' => 10],
            ['label' => '2', 'number' => 2],
        ]);
});

it('rejects unsupported enum sort options, missing payload fields and non-arrayable cases', function () {
    expect(fn () => ChoiceStatus::toEnumArray(99))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ChoiceStatus::toEnumArray(SORT_REGULAR, 99))->toThrow(InvalidArgumentException::class)
        ->and(fn () => NumericChoice::toEnumArrayable('missing'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ChoiceStatus::toEnumArrayable())->toThrow(LogicException::class)
        ->and(fn () => ChoiceStatus::toKeyValue('same', 'same'))->toThrow(InvalidArgumentException::class);
});

it('sorts enum labels using the current application locale', function () {
    app()->setLocale('en');
    expect(AccentedChoice::toKeyValue()->pluck('value')->all())->toBe(['Åland', 'Zebra']);

    app()->setLocale('sv');
    expect(AccentedChoice::toKeyValue()->pluck('value')->all())->toBe(['Zebra', 'Åland']);
});

it('preserves large integer and numeric string precision when sorting numerically', function () {
    expect(array_column(LargeNumericChoice::toEnumArrayable('number', SORT_NUMERIC), 'number'))->toBe([
        9007199254740992,
        9007199254740993,
    ])->and(LargeNumericChoice::toKeyValue(sortFlags: SORT_NUMERIC)->all())->toBe([
        ['key' => 9007199254740992, 'value' => '9007199254740992'],
        ['key' => 9007199254740993, 'value' => '9007199254740993'],
    ]);
});
