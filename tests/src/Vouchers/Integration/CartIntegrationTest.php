<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Events\VoucherRemoved;
use AIArmada\Vouchers\Exceptions\InvalidVoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Actions\ApplyVoucherToCart;
use AIArmada\Vouchers\Features\CartIntegration\Actions\RemoveVoucherFromCart;
use AIArmada\Vouchers\Features\CartIntegration\EntryPoints\CartManagerWithVouchers;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher as VoucherModel;
use AIArmada\Vouchers\Support\VoucherCartMetadata;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    config()->set('cart.money.default_currency', 'MYR');

    $manager = app(CartManagerInterface::class);

    if (! $manager instanceof CartManagerWithVouchers) {
        $proxy = CartManagerWithVouchers::fromCartManager($manager);

        app()->instance('cart', $proxy);
        Cart::clearResolvedInstance('cart');
    }

    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    config([
        'vouchers.stacking.rules' => [
            ['type' => 'max_vouchers', 'value' => 1],
        ],
        'vouchers.validation.check_user_limit' => false,
        'vouchers.validation.check_global_limit' => true,
        'vouchers.validation.check_min_cart_value' => true,
        'vouchers.code.case_sensitive' => true,
    ]);
});

test('applying a voucher registers dynamic condition metadata', function (): void {
    VoucherModel::create([
        'name' => 'Metadata Voucher',
        'code' => 'META10',
        'type' => VoucherType::Percentage,
        'value' => 10,
        'currency' => 'MYR',
        'description' => '10% off',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-meta', 'Test Product', 100);

    Cart::applyVoucher('META10');
    expect(Cart::hasVoucher('META10'))->toBeTrue()
        ->and(Cart::hasVoucher())->toBeTrue();
    expect(Cart::getAppliedVoucherCodes())->toBeArray()->toContain('META10');

    $cart = Cart::getCurrentCart();

    expect($cart->getDynamicConditions()->has('voucher_META10'))->toBeTrue();

    $metadata = $cart->getDynamicConditionMetadata();

    expect($metadata)->toHaveKey('voucher_META10')
        ->and($metadata['voucher_META10']['rule_factory_key'])->toBe(VoucherCondition::RULE_FACTORY_KEY)
        ->and($metadata['voucher_META10']['attributes']['voucher_code'])->toBe('META10');
});

test('voucher dynamic condition restores on new cart instance', function (): void {
    VoucherModel::create([
        'name' => 'Restore Voucher',
        'code' => 'RESTORE10',
        'type' => VoucherType::Percentage,
        'value' => 10,
        'currency' => 'MYR',
        'description' => '10% off',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-restore', 'Test Product', 120);
    Cart::applyVoucher('RESTORE10');

    /** @var CartManagerInterface $manager */
    $manager = app(CartManagerInterface::class);
    $newCart = $manager->getCartInstance('default');

    expect($newCart->getDynamicConditions()->has('voucher_RESTORE10'))->toBeTrue();
});

test('removing a voucher clears dynamic metadata', function (): void {
    VoucherModel::create([
        'name' => 'Removable Voucher',
        'code' => 'CLEANUP10',
        'type' => VoucherType::Percentage,
        'value' => 10,
        'currency' => 'MYR',
        'description' => '10% off',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-cleanup', 'Test Product', 150);
    Cart::applyVoucher('CLEANUP10');

    expect(Cart::hasVoucher('CLEANUP10'))->toBeTrue();
    Cart::removeVoucher('CLEANUP10');
    expect(Cart::hasVoucher('CLEANUP10'))->toBeFalse();

    $cart = Cart::getCurrentCart();

    expect($cart->getDynamicConditions()->has('voucher_CLEANUP10'))->toBeFalse()
        ->and($cart->getDynamicConditionMetadata())->not->toHaveKey('voucher_CLEANUP10');
});

test('can apply fixed amount voucher to cart', function (): void {
    VoucherModel::create([
        'name' => 'Test Voucher 20 Off',
        'code' => 'SAVE20',
        'type' => VoucherType::Fixed,
        'value' => 20,
        'currency' => 'MYR',
        'description' => '$20 off',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-save-20', 'Test Product', 50);

    Cart::applyVoucher('SAVE20');

    expect(Cart::hasVoucher('SAVE20'))->toBeTrue();
});

test('throws exception when applying invalid voucher', function (): void {
    Cart::add('sku-invalid', 'Test Product', 25.00, 1);

    Cart::applyVoucher('INVALID');
})->throws(InvalidVoucherException::class);

test('throws exception when applying expired voucher', function (): void {
    VoucherModel::create([
        'name' => 'Expired Voucher',
        'code' => 'EXPIRED',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subMonth(),
        'expires_at' => now()->subDay(),
    ]);

    Cart::add('sku-expired', 'Test Product', 120.00, 1);

    Cart::applyVoucher('EXPIRED');
})->throws(InvalidVoucherException::class);

test('throws exception when applying voucher below minimum cart value', function (): void {
    VoucherModel::create([
        'name' => 'Min Cart Voucher',
        'code' => 'MIN100',
        'type' => VoucherType::Fixed,
        'status' => 'active',
        'value' => 2000,
        'currency' => 'MYR',
        'min_cart_value' => 10000,
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-min-100', 'Test Product', 5000, 1);

    Cart::applyVoucher('MIN100');
})->throws(InvalidVoucherException::class);

test('can clear all vouchers from cart', function (): void {
    VoucherModel::create([
        'name' => 'First Voucher',
        'code' => 'FIRST',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    VoucherModel::create([
        'name' => 'Second Voucher',
        'code' => 'SECOND',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 5,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    config(['vouchers.stacking.rules' => [['type' => 'max_vouchers', 'value' => 2]]]);

    Cart::add('sku-multi', 'Test Product', 250.00, 1);

    Cart::applyVoucher('FIRST');
    Cart::applyVoucher('SECOND');

    expect(Cart::hasVoucher())->toBeTrue()
        ->and(count(Cart::getAppliedVouchers()))->toBe(2);

    Cart::clearVouchers();

    expect(Cart::hasVoucher())->toBeFalse()
        ->and(count(Cart::getAppliedVouchers()))->toBe(0);
});

test('respects maximum vouchers per cart', function (): void {
    config([
        'vouchers.stacking.rules' => [['type' => 'max_vouchers', 'value' => 1]],
        'vouchers.stacking.auto_replace' => false,
    ]);

    VoucherModel::create([
        'name' => 'First Voucher',
        'code' => 'FIRST',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    VoucherModel::create([
        'name' => 'Second Voucher',
        'code' => 'SECOND',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 5,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-max', 'Test Product', 200.00, 1);

    Cart::applyVoucher('FIRST');

    Cart::applyVoucher('SECOND');
})->throws(InvalidVoucherException::class, 'Maximum of 1 vouchers reached');

test('replaces voucher when max per cart and replacement enabled', function (): void {
    config([
        'vouchers.stacking.rules' => [['type' => 'max_vouchers', 'value' => 1]],
        'vouchers.stacking.auto_replace' => true,
    ]);

    VoucherModel::create([
        'name' => 'First Voucher',
        'code' => 'FIRST_REPL',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    VoucherModel::create([
        'name' => 'Second Voucher',
        'code' => 'SECOND_REPL',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 5,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-replace', 'Test Product', 200.00, 1);

    Cart::applyVoucher('FIRST_REPL');
    Cart::applyVoucher('SECOND_REPL');

    expect(Cart::hasVoucher('FIRST_REPL'))->toBeFalse()
        ->and(Cart::hasVoucher('SECOND_REPL'))->toBeTrue();
});

test('throws exception when applying same voucher twice', function (): void {
    VoucherModel::create([
        'name' => 'Duplicate Voucher',
        'code' => 'DUPLICATE',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-duplicate', 'Test Product', 90.00, 1);

    Cart::applyVoucher('DUPLICATE');
    Cart::applyVoucher('DUPLICATE');
})->throws(InvalidVoucherException::class, 'already applied');

test('can check if cart can add more vouchers', function (): void {
    config(['vouchers.stacking.rules' => [['type' => 'max_vouchers', 'value' => 2]]]);

    VoucherModel::create([
        'name' => 'Check Voucher',
        'code' => 'CHECK',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-check', 'Test Product', 250.00, 1);

    expect(Cart::canAddVoucher())->toBeTrue();

    Cart::applyVoucher('CHECK');

    VoucherModel::create([
        'name' => 'Second Check Voucher',
        'code' => 'CHECK2',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 5,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    expect(Cart::canAddVoucher())->toBeTrue();

    Cart::applyVoucher('CHECK2');

    expect(Cart::canAddVoucher())->toBeFalse();
});

test('dispatches voucher removed event', function (): void {
    Event::fake([VoucherRemoved::class]);

    VoucherModel::create([
        'name' => 'Remove Event Voucher',
        'code' => 'REMOVE_EVENT',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-remove-event', 'Test Product', 160.00, 1);

    Cart::applyVoucher('REMOVE_EVENT');
    Cart::removeVoucher('REMOVE_EVENT');

    Event::assertDispatched(VoucherRemoved::class);
});

test('voucher with case insensitive code works', function (): void {
    config(['vouchers.code.case_sensitive' => false]);

    VoucherModel::create([
        'name' => 'Lowercase Voucher',
        'code' => 'LOWERCASE',
        'type' => VoucherType::Percentage,
        'status' => 'active',
        'value' => 10,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-lowercase', 'Test Product', 110.00, 1);

    Cart::applyVoucher('lowercase');

    expect(Cart::hasVoucher('LOWERCASE'))->toBeTrue()
        ->and(Cart::hasVoucher())->toBeTrue();
});

test('free shipping voucher is identified correctly', function (): void {
    VoucherModel::create([
        'name' => 'Free Shipping Voucher',
        'code' => 'FREESHIP',
        'type' => VoucherType::FreeShipping,
        'status' => 'active',
        'value' => 0,
        'currency' => 'MYR',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-free-shipping', 'Test Product', 130.00, 1);

    Cart::applyVoucher('FREESHIP');

    $voucher = Cart::getVoucherCondition('FREESHIP');

    expect($voucher)->not->toBeNull()
        ->and($voucher->isFreeShipping())->toBeTrue();
});

test('direct voucher application recalculates its capped discount after cart changes', function (): void {
    VoucherModel::create([
        'name' => 'Capped Percentage Voucher',
        'code' => 'DIRECT-CAP',
        'type' => VoucherType::Percentage,
        'value' => 5000,
        'max_discount' => 1500,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-direct-cap', 'Capped Item', 100.00, 1);
    Cart::applyVoucher('DIRECT-CAP');

    expect(Cart::total()->getAmount())->toBe(8500);

    Cart::update('sku-direct-cap', ['quantity' => ['value' => 2]]);

    expect(Cart::total()->getAmount())->toBe(18500);

    Cart::update('sku-direct-cap', ['quantity' => ['value' => 1], 'price' => 30.00]);

    expect(Cart::total()->getAmount())->toBe(1500);

    Cart::update('sku-direct-cap', ['price' => 20.00]);

    expect(Cart::total()->getAmount())->toBe(1000);

    $dynamic = Cart::getCurrentCart()->getDynamicConditions()->get('voucher_DIRECT-CAP');

    expect($dynamic)->not->toBeNull()
        ->and($dynamic->getValue())->toBe('-50%')
        ->and($dynamic->getMaxDiscount())->toBe(1500);
});

test('direct free shipping waives the current shipping charge after cart changes', function (bool $lazy): void {
    config()->set('cart.performance.lazy_pipeline', $lazy);

    VoucherModel::create([
        'name' => 'Direct Free Shipping',
        'code' => 'DIRECT-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-direct-free-ship', 'Free Shipping Item', 100.00, 1);
    Cart::applyVoucher('DIRECT-FREE-SHIP');

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::addShipping('Standard Shipping', 8.00);

    expect(Cart::total()->getAmount())->toBe(10000)
        ->and(Cart::subtotal()->getAmount())->toBe(10000)
        ->and(Cart::subtotalWithoutConditions()->getAmount())->toBe(10000);

    Cart::addShipping('Express Shipping', 15.00);

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::addShipping('Economy Shipping', 5.00);

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::removeShipping();

    expect(Cart::total()->getAmount())->toBe(10000);

    $dynamic = Cart::getCurrentCart()->getDynamicConditions()->get('voucher_DIRECT-FREE-SHIP');

    expect($dynamic)->not->toBeNull()
        ->and($dynamic->getValue())->toBe('+0')
        ->and($dynamic->getTargetDefinition()->application)->toBe(ConditionApplication::FREE_SHIPPING);
})->with([
    'lazy pipeline' => [true],
    'eager pipeline' => [false],
]);

test('metadata free shipping waives the current shipping charge after cart changes', function (bool $lazy): void {
    config()->set('cart.performance.lazy_pipeline', $lazy);

    VoucherModel::create([
        'name' => 'Metadata Free Shipping',
        'code' => 'META-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-meta-free-ship', 'Metadata Free Shipping Item', 100.00, 1);
    Cart::setMetadata(VoucherCartMetadata::VOUCHER_CODES, ['META-FREE-SHIP']);

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::addShipping('Standard Shipping', 8.00);

    expect(Cart::total()->getAmount())->toBe(10000);

    $stored = Cart::getConditions()->get('voucher_META-FREE-SHIP');

    expect($stored)->not->toBeNull()
        ->and($stored->getValue())->toBe('+0')
        ->and($stored->getTargetDefinition()->application)->toBe(ConditionApplication::FREE_SHIPPING);

    Cart::addShipping('Express Shipping', 15.00);

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::addShipping('Economy Shipping', 5.00);

    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::removeShipping();

    expect(Cart::total()->getAmount())->toBe(10000);
})->with([
    'lazy pipeline' => [true],
    'eager pipeline' => [false],
]);

test('a nonqualifying free shipping voucher does not waive shipping', function (): void {
    VoucherModel::create([
        'name' => 'Minimum Free Shipping',
        'code' => 'MIN-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'min_cart_value' => 20000,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-min-free-ship', 'Minimum Free Shipping Item', 100.00, 1);
    Cart::addShipping('Standard Shipping', 8.00);

    expect(fn () => Cart::applyVoucher('MIN-FREE-SHIP'))
        ->toThrow(InvalidVoucherException::class);

    expect(Cart::total()->getAmount())->toBe(10800)
        ->and(Cart::getConditions()->has('voucher_MIN-FREE-SHIP'))->toBeFalse();
});

test('a nonqualifying metadata free shipping voucher does not waive shipping', function (): void {
    VoucherModel::create([
        'name' => 'Metadata Minimum Free Shipping',
        'code' => 'META-MIN-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'min_cart_value' => 20000,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-meta-min-free-ship', 'Metadata Minimum Free Shipping Item', 100.00, 1);
    Cart::addShipping('Standard Shipping', 8.00);
    Cart::setMetadata(VoucherCartMetadata::VOUCHER_CODES, ['META-MIN-FREE-SHIP']);

    expect(Cart::total()->getAmount())->toBe(10800)
        ->and(Cart::getConditions()->has('voucher_META-MIN-FREE-SHIP'))->toBeFalse();
});

test('direct free shipping stops waiving when the voucher stops qualifying', function (): void {
    VoucherModel::create([
        'name' => 'Conditional Free Shipping',
        'code' => 'CONDITIONAL-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'min_cart_value' => 20000,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-conditional-free-ship', 'Conditional Free Shipping Item', 250.00, 1);
    Cart::addShipping('Standard Shipping', 8.00);
    Cart::applyVoucher('CONDITIONAL-FREE-SHIP');

    expect(Cart::total()->getAmount())->toBe(25000);

    Cart::update('sku-conditional-free-ship', ['price' => 100.00]);

    expect(Cart::total()->getAmount())->toBe(10800)
        ->and(Cart::getConditions()->has('voucher_CONDITIONAL-FREE-SHIP'))->toBeFalse();
});

test('direct and metadata free shipping do not waive shipping twice', function (): void {
    VoucherModel::create([
        'name' => 'Stacked Free Shipping',
        'code' => 'STACKED-FREE-SHIP',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-stacked-free-ship', 'Stacked Free Shipping Item', 100.00, 1);
    Cart::addShipping('Standard Shipping', 8.00);
    Cart::applyVoucher('STACKED-FREE-SHIP');
    Cart::setMetadata(VoucherCartMetadata::VOUCHER_CODES, ['STACKED-FREE-SHIP']);

    expect(Cart::total()->getAmount())->toBe(10000)
        ->and(Cart::getConditions()->filter(
            static fn ($condition): bool => $condition->getType() === 'voucher',
        ))->toHaveCount(1);

    Cart::addShipping('Express Shipping', 15.00);

    expect(Cart::total()->getAmount())->toBe(10000);
});

test('metadata voucher application recalculates its capped discount after cart changes', function (): void {
    VoucherModel::create([
        'name' => 'Metadata Capped Voucher',
        'code' => 'META-CAP',
        'type' => VoucherType::Percentage,
        'value' => 5000,
        'max_discount' => 1500,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);

    Cart::add('sku-meta-cap', 'Metadata Capped Item', 100.00, 1);
    Cart::setMetadata(VoucherCartMetadata::VOUCHER_CODES, ['META-CAP']);

    expect(Cart::total()->getAmount())->toBe(8500);

    $stored = Cart::getConditions()->get('voucher_META-CAP');

    expect($stored)->not->toBeNull()
        ->and($stored->getValue())->toBe('-50%')
        ->and($stored->getMaxDiscount())->toBe(1500);

    Cart::update('sku-meta-cap', ['quantity' => ['value' => 2]]);

    expect(Cart::total()->getAmount())->toBe(18500);

    Cart::update('sku-meta-cap', ['quantity' => ['value' => 1], 'price' => 20.00]);

    expect(Cart::total()->getAmount())->toBe(1000);
});

test('actual voucher application and removal preserve distinct consented source occurrences', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $owner = OwnerContext::resolve();
    expect($owner)->not->toBeNull();
    config()->set('signals.owner.auto_assign_on_create', true);
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.auto_assign_on_create', true);
    config()->set('vouchers.owner.include_global', false);

    $property = TrackedProperty::query()->create(['name' => 'Voucher producer', 'slug' => 'voucher-producer']);
    $voucher = VoucherModel::create([
        'name' => 'Voucher telemetry test',
        'code' => 'SIGNAL10',
        'type' => VoucherType::Percentage,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addMonth(),
    ]);
    $cart = new AIArmada\Cart\Cart((new InMemoryStorage)->withOwner($owner), 'voucher-producer', events: null);
    $cart->add('sku-voucher', 'Voucher item', 1000, 1);
    $consent = app(ManageSignalConsent::class);

    ApplyVoucherToCart::run($cart, $voucher->code);
    RemoveVoucherFromCart::run($cart, $voucher->code);
    expect($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'voucher-subject', ['analytics'], CarbonImmutable::now()->addDay()));
    ApplyVoucherToCart::run($cart, $voucher->code);
    RemoveVoucherFromCart::run($cart, $voucher->code);
    ApplyVoucherToCart::run($cart, $voucher->code);
    RemoveVoucherFromCart::run($cart, $voucher->code);
    app(ProcessSignalInbox::class)->run();
    expect($property->events()->where('event_name', 'voucher.applied')->count())->toBe(2)
        ->and($property->events()->where('event_name', 'voucher.removed')->count())->toBe(2)
        ->and($property->events()->distinct()->count('source_event_id'))->toBe(4)
        ->and((int) $property->events()->sum('revenue_minor'))->toBe(0);

    $consent->withdraw($property->id, 'voucher-subject');
    ApplyVoucherToCart::run($cart, $voucher->code);
    app(ProcessSignalInbox::class)->run();
    expect($property->events()->count())->toBe(4);
});
