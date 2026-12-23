<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Macros\CollectionMacro;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

it('converts collection entry keys and values into a reindexed list', function () {
    $source = collect(['pending' => 'Pending', 42 => 'Active']);

    expect($source->toKeyValueFromArray()->all())->toBe([
        ['key' => 'pending', 'value' => 'Pending'],
        ['key' => 42, 'value' => 'Active'],
    ])->and($source->toKeyValueFromArray('value', 'label')->all())->toBe([
        ['value' => 'pending', 'label' => 'Pending'],
        ['value' => 42, 'label' => 'Active'],
    ])->and($source->all())->toBe(['pending' => 'Pending', 42 => 'Active'])
        ->and(collect()->toKeyValueFromArray()->all())->toBe([]);
});

it('preserves outer collection keys and selected object properties', function () {
    $model = new #[Unguarded] class extends Model
    {
        use HasFactory;
    };
    $model->fill(['id' => 8, 'name' => 'Ada', 'hex' => '#ff00ff', 'active' => true]);

    $items = collect([
        5 => $model,
        'other' => (object) ['id' => 10, 'name' => 'Lin', 'hex' => '#ffffff', 'active' => false],
    ]);

    expect($items->toKeyValueFromObject('id', 'name', 'value', 'label', ['color' => 'hex', 'active'])->all())->toBe([
        5 => ['color' => '#ff00ff', 'active' => true, 'value' => 8, 'label' => 'Ada'],
        'other' => ['color' => '#ffffff', 'active' => false, 'value' => 10, 'label' => 'Lin'],
    ])->and($items->toKeyValueFromObject('id', 'name')->all())->toBe([
        5 => ['key' => 8, 'value' => 'Ada'],
        'other' => ['key' => 10, 'value' => 'Lin'],
    ])->and($model->newCollection([$model])->toKeyValueFromObject('id', 'name')->all())->toBe([
        ['key' => 8, 'value' => 'Ada'],
    ]);
});

it('rejects duplicate output field names even for empty collections', function () {
    expect(fn () => collect()->toKeyValueFromArray('same', 'same'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => collect()->toKeyValueFromObject('id', 'name', 'same', 'same'))->toThrow(InvalidArgumentException::class);
});

it('does not replace an existing collection macro when registering', function () {
    $macros = new ReflectionProperty(Collection::class, 'macros');
    $originalMacros = $macros->getValue();

    try {
        Collection::macro('toKeyValueFromArray', fn (): string => 'application macro');

        CollectionMacro::register();

        expect(collect()->toKeyValueFromArray())->toBe('application macro');
    } finally {
        $macros->setValue(null, $originalMacros);
    }
});

it('supports Laravel data paths and missing properties when projecting objects', function () {
    $items = collect([(object) ['account' => (object) ['id' => 8]]]);

    expect($items->toKeyValueFromObject('account.id', 'name', keysToPreserve: ['missing'])->all())->toBe([
        ['missing' => null, 'key' => 8, 'value' => null],
    ]);
});
