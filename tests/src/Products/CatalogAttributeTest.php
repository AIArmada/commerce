<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Products\Actions\ApplyAttributeChanges;
use AIArmada\Products\Enums\AttributeType;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\AttributeValue;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Products\Persistence\CustomAttributeValues;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('serializes values through the attribute type when applying changes', function (): void {
    $product = Product::create(['name' => 'Serialization Product', 'price' => 1000]);

    Attribute::create(['code' => 'applied_tags', 'name' => 'Tags', 'type' => AttributeType::Multiselect]);
    Attribute::create(['code' => 'applied_flag', 'name' => 'Flag', 'type' => AttributeType::Boolean]);

    app(CustomAttributeValues::class)->set($product, 'applied_tags', ['a']);
    app(CustomAttributeValues::class)->set($product, 'applied_flag', false);

    $result = app(ApplyAttributeChanges::class)->execute($product, [
        'applied_tags' => ['a', 'b'],
        'applied_flag' => true,
    ]);

    expect($result->getCustomAttribute('applied_tags'))->toBe(['a', 'b'])
        ->and($result->getCustomAttribute('applied_flag'))->toBeTrue()
        ->and(AttributeValue::query()->whereHas('attribute', fn ($q) => $q->where('code', 'applied_tags'))->firstOrFail()->getAttributes()['value'])
        ->toBeJson();
});

it('fails loudly for unknown attribute codes', function (): void {
    $product = Product::create(['name' => 'Unknown Code Product', 'price' => 1000]);

    expect(fn () => app(ApplyAttributeChanges::class)->execute($product, ['missing_code' => 'x']))
        ->toThrow(ModelNotFoundException::class);
});

it('returns the instance when the product vanishes mid-apply', function (): void {
    $product = Product::create(['name' => 'Vanished Product', 'price' => 1000]);

    Attribute::create(['code' => 'vanished_note', 'name' => 'Note', 'type' => AttributeType::Text]);

    Event::listen('eloquent.created: ' . AttributeValue::class, function () use ($product): void {
        DB::table((new Product)->getTable())->where('id', $product->id)->delete();
    });

    try {
        $result = app(ApplyAttributeChanges::class)->execute($product, ['vanished_note' => 'after']);
    } finally {
        Event::forget('eloquent.created: ' . AttributeValue::class);
    }

    expect($result)->toBeInstanceOf(Product::class);
});

it('applies serialized changes to variants', function (): void {
    $product = Product::create(['name' => 'Variant Attr Product', 'price' => 1000]);
    $variant = Variant::create(['product_id' => $product->id, 'name' => 'V1', 'sku' => 'VATTR-1']);

    Attribute::create(['code' => 'variant_note', 'name' => 'Note', 'type' => AttributeType::Text]);
    app(CustomAttributeValues::class)->set($variant, 'variant_note', 'old');

    $result = app(ApplyAttributeChanges::class)->forVariant($variant, ['variant_note' => 'new']);

    expect($result->getCustomAttribute('variant_note'))->toBe('new');
});

it('refuses attribute values attached to non-catalog models', function (): void {
    $attribute = Attribute::create(['code' => 'stray_value', 'name' => 'Stray', 'type' => AttributeType::Text]);
    $user = User::query()->create(['name' => 'Stray', 'email' => 'stray-attr@example.com', 'password' => 'secret']);
    $product = Product::create(['name' => 'Stray Host', 'price' => 1000]);

    expect(fn () => AttributeValue::create([
        'attribute_id' => $attribute->id,
        'attributable_type' => $user->getMorphClass(),
        'attributable_id' => $user->getKey(),
        'value' => 'junk',
    ]))->toThrow(InvalidArgumentException::class, 'products or variants');

    $value = AttributeValue::create([
        'attribute_id' => $attribute->id,
        'attributable_type' => $product->getMorphClass(),
        'attributable_id' => $product->getKey(),
        'value' => 'kept',
    ]);

    expect($value->exists)->toBeTrue();
});

it('loads attribute definitions once when applying multiple changes', function (string $target, string $method, array $changes): void {
    $product = Product::create(['name' => 'Batched Product', 'price' => 1000]);
    $model = $target === 'variant'
        ? Variant::create(['product_id' => $product->id, 'name' => 'V-Batch', 'sku' => 'VBATCH-1'])
        : $product;

    foreach (array_keys($changes) as $code) {
        Attribute::create(['code' => $code, 'name' => ucfirst($code), 'type' => AttributeType::Text]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $result = app(ApplyAttributeChanges::class)->{$method}($model, $changes);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $definitionQueries = array_filter(
        $queries,
        static fn (array $query): bool => str_contains($query['query'], 'from "product_attributes"')
            && str_contains($query['query'], '"code"'),
    );

    expect($definitionQueries)->toHaveCount(1)
        ->and(reset($definitionQueries)['query'])->toContain('in (');

    foreach ($changes as $code => $value) {
        expect($result->getCustomAttribute($code))->toBe($value);
    }
})->with([
    'product' => ['product', 'execute', ['batch_color' => 'Red', 'batch_material' => 'Steel', 'batch_finish' => 'Matte']],
    'variant' => ['variant', 'forVariant', ['v_batch_color' => 'Blue', 'v_batch_material' => 'Oak', 'v_batch_finish' => 'Gloss']],
]);

it('rolls back all attribute changes when a code is missing', function (string $target, string $method): void {
    $product = Product::create(['name' => 'Rollback Product', 'price' => 1000]);
    $model = $target === 'variant'
        ? Variant::create(['product_id' => $product->id, 'name' => 'V-Rollback', 'sku' => 'VROLLBACK-1'])
        : $product;

    Attribute::create(['code' => 'rollback_keep', 'name' => 'Keep', 'type' => AttributeType::Text]);

    expect(fn () => app(ApplyAttributeChanges::class)->{$method}($model, [
        'rollback_keep' => 'should_rollback',
        'rollback_missing' => 'boom',
    ]))->toThrow(ModelNotFoundException::class);

    expect($model->fresh()->getCustomAttribute('rollback_keep'))->toBeNull();
})->with([
    'product' => ['product', 'execute'],
    'variant' => ['variant', 'forVariant'],
]);

it('distinguishes numeric-looking attribute codes when applying changes', function (): void {
    $product = Product::create(['name' => 'Numeric Code Product', 'price' => 1000]);

    Attribute::create(['code' => '01', 'name' => 'Zero One', 'type' => AttributeType::Text]);
    Attribute::create(['code' => '1', 'name' => 'One', 'type' => AttributeType::Text]);

    $result = app(ApplyAttributeChanges::class)->execute($product, [
        '01' => 'leading-zero',
        '1' => 'single-digit',
    ]);

    expect($result->getCustomAttribute('01'))->toBe('leading-zero')
        ->and($result->getCustomAttribute('1'))->toBe('single-digit');
});
