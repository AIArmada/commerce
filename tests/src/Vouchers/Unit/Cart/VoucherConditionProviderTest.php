<?php

declare(strict_types=1);

namespace Tests\Vouchers\Unit\Cart;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Features\CartIntegration\Api\VoucherValidation;
use AIArmada\Vouchers\Features\CartIntegration\Extensions\VoucherConditionProvider;
use Mockery;

beforeEach(function (): void {
    $this->validator = Mockery::mock(VoucherValidation::class);
    $this->provider = new VoucherConditionProvider($this->validator);
});

afterEach(function (): void {
    Mockery::close();
});

/**
 * Creates a cart for testing.
 */
function createCartForVoucherConditionTest(array $metadata = []): Cart
{
    $cart = new Cart(new InMemoryStorage, 'voucher-condition-test', conditionProviderRegistry: new ConditionProviderRegistry);
    foreach ($metadata as $key => $value) {
        $cart->setMetadata($key, $value);
    }

    return $cart;
}

/**
 * Creates a VoucherData object for testing.
 *
 * Note: For percentages, value is in basis points (1000 = 10%, 1250 = 12.5%).
 * For fixed amounts, value is in cents (1000 = $10.00).
 */
function createVoucherData(
    string $id = 'voucher-123',
    string $code = 'SAVE10',
    VoucherType $type = VoucherType::Percentage,
    int $value = 1000,
    ?string $description = 'Save 10%',
    ?int $minCartValue = null,
    ?int $maxDiscount = null,
    ?string $currency = 'USD'
): VoucherData {
    return VoucherData::fromArray([
        'id' => $id,
        'code' => $code,
        'name' => $description ?? $code,
        'type' => $type,
        'value' => $value,
        'description' => $description,
        'min_cart_value' => $minCartValue,
        'max_discount' => $maxDiscount,
        'currency' => $currency,
        'status' => 'active',
    ]);
}

/**
 * Creates a valid VoucherValidationResult.
 */
function createValidValidationResult(?VoucherData $voucher = null): VoucherValidationResult
{
    return VoucherValidationResult::valid($voucher === null ? [] : ['voucher' => $voucher->toArray()]);
}

/**
 * Creates an invalid VoucherValidationResult.
 */
function createInvalidValidationResult(string $reason = 'Voucher is invalid'): VoucherValidationResult
{
    return VoucherValidationResult::invalid($reason);
}

describe('VoucherConditionProvider getType', function (): void {
    it('returns voucher type', function (): void {
        expect($this->provider->getType())->toBe('voucher');
    });
});

describe('VoucherConditionProvider getPriority', function (): void {
    it('returns priority 100', function (): void {
        expect($this->provider->getPriority())->toBe(100);
    });
});

describe('VoucherConditionProvider getConditionsFor', function (): void {
    it('returns empty array when no voucher codes in metadata', function (): void {
        $cart = createCartForVoucherConditionTest();

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toBeEmpty();
    });

    it('returns empty array when voucher codes array is empty', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => []]);

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toBeEmpty();
    });

    it('skips voucher when not found in service', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['INVALID']]);

        $this->validator->shouldReceive('validate')
            ->with('INVALID', $cart)
            ->once()
            ->andReturn(createInvalidValidationResult('Voucher not found.'));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toBeEmpty();
    });

    it('skips voucher when validation fails', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['EXPIRED']]);
        $this->validator->shouldReceive('validate')
            ->with('EXPIRED', $cart)
            ->once()
            ->andReturn(createInvalidValidationResult('Voucher has expired'));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toBeEmpty();
    });

    it('creates condition for valid percentage voucher', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10']]);
        $voucher = createVoucherData(
            code: 'SAVE10',
            type: VoucherType::Percentage,
            value: 1000, // 10% = 1000 basis points
        );

        $this->validator->shouldReceive('validate')
            ->with('SAVE10', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        expect($conditions[0])->toBeInstanceOf(CartCondition::class);
        expect($conditions[0]->getName())->toBe('voucher_SAVE10');
        expect($conditions[0]->getType())->toBe('voucher');
        expect($conditions[0]->getValue())->toBe('-10%');
    });

    it('creates condition for valid fixed voucher', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['FIXED20']]);
        $voucher = createVoucherData(
            code: 'FIXED20',
            type: VoucherType::Fixed,
            value: 2000, // $20.00 = 2000 cents
        );

        $this->validator->shouldReceive('validate')
            ->with('FIXED20', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        expect($conditions[0]->getValue())->toBe('-2000');
    });

    it('creates condition for free shipping voucher', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['FREESHIP']]);
        $cart->add('freeship-item', 'Free shipping item', 10000, 1);
        $cart->addShipping('Standard Shipping', 800, null, 'standard');
        $voucher = createVoucherData(
            code: 'FREESHIP',
            type: VoucherType::FreeShipping,
            value: 0,
        );

        $this->validator->shouldReceive('validate')
            ->with('FREESHIP', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        $cart->addCondition($conditions[0]);

        expect($conditions)->toHaveCount(1)
            ->and($conditions[0]->getValue())->toBe('+0')
            ->and($conditions[0]->getTargetDefinition()->application)->toBe(ConditionApplication::FREE_SHIPPING)
            ->and($cart->total()->getAmount())->toBe(10000);
    });

    it('handles multiple voucher codes', function (): void {
        config()->set('vouchers.stacking.rules', [
            ['type' => 'max_vouchers', 'value' => 5],
        ]);

        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10', 'FIXED5']]);
        $voucher1 = createVoucherData(code: 'SAVE10', type: VoucherType::Percentage, value: 1000); // 10%
        $voucher2 = createVoucherData(code: 'FIXED5', type: VoucherType::Fixed, value: 500); // $5.00

        $this->validator->shouldReceive('validate')
            ->with('SAVE10', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher1));

        $this->validator->shouldReceive('validate')
            ->with('FIXED5', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher2));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(2);
    });

    it('includes voucher attributes in condition', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['TEST']]);
        $voucher = createVoucherData(
            id: 'voucher-abc',
            code: 'TEST',
            type: VoucherType::Percentage,
            value: 1500, // 15% = 1500 basis points
            description: 'Test discount',
            minCartValue: 5000, // $50.00 = 5000 cents
            maxDiscount: 10000, // $100.00 = 10000 cents
            currency: 'EUR'
        );

        $this->validator->shouldReceive('validate')
            ->with('TEST', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        $attributes = $conditions[0]->getAttributes();
        expect($attributes['voucher_id'])->toBe('voucher-abc');
        expect($attributes['voucher_code'])->toBe('TEST');
        expect($attributes['voucher_type'])->toBe('percentage');
        expect($attributes['description'])->toBe('Test discount');
        expect($attributes['min_cart_value'])->toBe(5000);
        expect($attributes['max_discount'])->toBe(10000);
        expect($attributes['currency'])->toBe('EUR');
    });

    it('sets correct target for percentage voucher', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['PERCENT']]);
        $voucher = createVoucherData(code: 'PERCENT', type: VoucherType::Percentage, value: 1000); // 10%

        $this->validator->shouldReceive('validate')
            ->with('PERCENT', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        $targetArray = $conditions[0]->getTargetDefinition()->toArray();
        expect($targetArray['scope'])->toBe(ConditionScope::CART->value);
        expect($targetArray['phase'])->toBe(ConditionPhase::CART_SUBTOTAL->value);
        expect($targetArray['application'])->toBe(ConditionApplication::AGGREGATE->value);
    });

    it('sets correct target for free shipping voucher', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SHIP']]);
        $voucher = createVoucherData(code: 'SHIP', type: VoucherType::FreeShipping, value: 0);

        $this->validator->shouldReceive('validate')
            ->with('SHIP', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        $targetArray = $conditions[0]->getTargetDefinition()->toArray();
        expect($targetArray['phase'])->toBe(ConditionPhase::SHIPPING->value)
            ->and($targetArray['application'])->toBe(ConditionApplication::FREE_SHIPPING->value);
    });

    it('caps a percentage voucher condition at its maximum discount', function (): void {
        config()->set('vouchers.stacking.rules', []);
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['CAP10']]);
        $cart->add('sku-cap', 'Cap item', 10000, 1);
        $voucher = createVoucherData(code: 'CAP10', type: VoucherType::Percentage, value: 5000, maxDiscount: 1000);

        $this->validator->shouldReceive('validate')
            ->with('CAP10', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);
        $cart->addCondition($conditions[0]);

        expect($conditions)->toHaveCount(1)
            ->and($conditions[0]->getValue())->toBe('-50%')
            ->and($conditions[0]->getMaxDiscount())->toBe(1000)
            ->and($cart->subtotal()->getAmount())->toBe(9000);
    });

    it('honors an explicit cart condition target on the voucher', function (): void {
        config()->set('vouchers.stacking.rules', []);
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['TARGETED']]);
        $voucher = createVoucherData(code: 'TARGETED', type: VoucherType::Fixed, value: 500);
        $voucher = VoucherData::fromArray([
            ...$voucher->toArray(),
            'target_definition' => [
                'scope' => ConditionScope::CART->value,
                'phase' => ConditionPhase::GRAND_TOTAL->value,
                'application' => ConditionApplication::AGGREGATE->value,
            ],
        ]);

        $this->validator->shouldReceive('validate')
            ->with('TARGETED', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1)
            ->and($conditions[0]->getTargetDefinition()->phase)->toBe(ConditionPhase::GRAND_TOTAL);
    });

    it('skips metadata vouchers denied by the stacking policy', function (): void {
        config()->set('vouchers.stacking.rules', [
            ['type' => 'max_vouchers', 'value' => 1],
        ]);
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['FIRST', 'SECOND']]);
        $first = createVoucherData(id: 'first', code: 'FIRST');
        $second = createVoucherData(id: 'second', code: 'SECOND');

        $this->validator->shouldReceive('validate')
            ->with('FIRST', $cart)
            ->once()
            ->andReturn(createValidValidationResult($first));

        $this->validator->shouldReceive('validate')
            ->with('SECOND', $cart)
            ->once()
            ->andReturn(createValidValidationResult($second));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1)
            ->and($conditions[0]->getAttributes()['voucher_code'])->toBe('FIRST');
    });
});

describe('VoucherConditionProvider validate', function (): void {
    it('returns true for non-voucher condition types', function (): void {
        $cart = createCartForVoucherConditionTest();
        $condition = new CartCondition(
            name: 'OTHER',
            type: 'tax',
            target: [
                'scope' => ConditionScope::CART->value,
                'phase' => ConditionPhase::CART_SUBTOTAL->value,
                'application' => ConditionApplication::AGGREGATE->value,
            ],
            value: '10%'
        );

        $result = $this->provider->validate($condition, $cart);

        expect($result)->toBeTrue();
    });

    it('returns true for valid voucher condition', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['VALID']]);
        $condition = new CartCondition(
            name: 'voucher_VALID',
            type: 'voucher',
            target: [
                'scope' => ConditionScope::CART->value,
                'phase' => ConditionPhase::CART_SUBTOTAL->value,
                'application' => ConditionApplication::AGGREGATE->value,
            ],
            attributes: ['voucher_code' => 'VALID', 'voucher_id' => 'voucher-123', 'voucher_data' => createVoucherData(code: 'VALID')->toArray()],
            value: '-10%'
        );

        $this->validator->shouldReceive('validate')
            ->with('VALID', $cart)
            ->once()
            ->andReturn(createValidValidationResult(createVoucherData(code: 'VALID')));

        $result = $this->provider->validate($condition, $cart);

        expect($result)->toBeTrue();
    });

    it('returns false for invalid voucher condition', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['EXPIRED']]);
        $condition = new CartCondition(
            name: 'voucher_EXPIRED',
            type: 'voucher',
            target: [
                'scope' => ConditionScope::CART->value,
                'phase' => ConditionPhase::CART_SUBTOTAL->value,
                'application' => ConditionApplication::AGGREGATE->value,
            ],
            attributes: ['voucher_code' => 'EXPIRED', 'voucher_id' => 'voucher-123'],
            value: '-10%'
        );

        $this->validator->shouldReceive('validate')
            ->with('EXPIRED', $cart)
            ->once()
            ->andReturn(createInvalidValidationResult('Voucher expired'));

        $result = $this->provider->validate($condition, $cart);

        expect($result)->toBeFalse();
    });
});

describe('VoucherConditionProvider edge cases', function (): void {
    it('processes mixed valid and invalid vouchers', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['VALID', 'INVALID', 'NOTFOUND']]);

        $validVoucher = createVoucherData(code: 'VALID', type: VoucherType::Percentage, value: 1000); // 10%

        $this->validator->shouldReceive('validate')
            ->with('NOTFOUND', $cart)
            ->once()
            ->andReturn(createInvalidValidationResult('Voucher not found.'));

        $this->validator->shouldReceive('validate')
            ->with('VALID', $cart)
            ->once()
            ->andReturn(createValidValidationResult($validVoucher));

        $this->validator->shouldReceive('validate')
            ->with('INVALID', $cart)
            ->once()
            ->andReturn(createInvalidValidationResult());

        $conditions = $this->provider->getConditionsFor($cart);

        // Only the valid voucher should create a condition
        expect($conditions)->toHaveCount(1);
        expect($conditions[0]->getName())->toBe('voucher_VALID');
    });

    it('handles fixed voucher with decimal value', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['DECIMAL']]);
        $voucher = createVoucherData(
            code: 'DECIMAL',
            type: VoucherType::Fixed,
            value: 2550, // $25.50 = 2550 cents
        );

        $this->validator->shouldReceive('validate')
            ->with('DECIMAL', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        // Fixed values are stored as cents, output as raw integer
        expect($conditions[0]->getValue())->toBe('-2550');
    });

    it('handles percentage voucher with decimal percentage', function (): void {
        $cart = createCartForVoucherConditionTest(['voucher_codes' => ['PERCENT']]);
        $voucher = createVoucherData(
            code: 'PERCENT',
            type: VoucherType::Percentage,
            value: 1250, // 12.5% = 1250 basis points
        );

        $this->validator->shouldReceive('validate')
            ->with('PERCENT', $cart)
            ->once()
            ->andReturn(createValidValidationResult($voucher));

        $conditions = $this->provider->getConditionsFor($cart);

        expect($conditions)->toHaveCount(1);
        expect($conditions[0]->getValue())->toBe('-12.5%');
    });
});

it('does not recreate a removed metadata voucher or duplicate normalized codes', function (): void {
    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10', ' save10 ']]);
    $voucher = createVoucherData();
    $this->validator->shouldReceive('validate')->with('SAVE10', $cart)->once()->andReturn(createValidValidationResult($voucher));

    $conditions = $this->provider->getConditionsFor($cart);
    expect($conditions)->toHaveCount(1);

    $cart->setMetadata('voucher_codes', []);
    expect($this->provider->validate($conditions[0], $cart))->toBeFalse();
});

it('rejects a provider condition when the same code resolves to another voucher', function (): void {
    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10']]);
    $selected = createVoucherData(id: 'selected');
    $replacement = createVoucherData(id: 'replacement');

    $this->validator->shouldReceive('validate')->with('SAVE10', $cart)->twice()->andReturn(
        createValidValidationResult($selected),
        createValidValidationResult($replacement),
    );

    $condition = $this->provider->getConditionsFor($cart)[0];

    expect($this->provider->validate($condition, $cart))->toBeFalse();
});

it('rejects provider conditions without voucher identity before validation', function (): void {
    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10']]);
    $condition = new CartCondition(
        name: 'voucher_SAVE10',
        type: 'voucher',
        target: [
            'scope' => ConditionScope::CART->value,
            'phase' => ConditionPhase::CART_SUBTOTAL->value,
            'application' => ConditionApplication::AGGREGATE->value,
        ],
        attributes: ['voucher_code' => 'SAVE10'],
        value: '-10%',
    );

    $this->validator->shouldNotReceive('validate');

    expect($this->provider->validate($condition, $cart))->toBeFalse();
});

it('rejects a provider condition when discount terms change for the same voucher', function (): void {
    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SAVE10']]);
    $selected = createVoucherData(value: 1000);
    $updated = createVoucherData(value: 500);

    $this->validator->shouldReceive('validate')->with('SAVE10', $cart)->twice()->andReturn(
        createValidValidationResult($selected),
        createValidValidationResult($updated),
    );

    $condition = $this->provider->getConditionsFor($cart)[0];

    expect($this->provider->validate($condition, $cart))->toBeFalse();
});

it('seeds stacking with vouchers that are already direct cart conditions', function (): void {
    config()->set('vouchers.stacking.rules', [['type' => 'max_vouchers', 'value' => 1]]);

    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['METADATA10']]);
    $cart->add('direct-item', 'Direct item', 10000, 1);

    $direct = createVoucherData(id: 'direct-voucher', code: 'DIRECT10');
    $cart->addCondition((new VoucherCondition($direct, 100, dynamic: false))->toCartCondition());

    $metadata = createVoucherData(id: 'metadata-voucher', code: 'METADATA10');
    $this->validator->shouldReceive('validate')
        ->with('METADATA10', $cart)
        ->once()
        ->andReturn(createValidValidationResult($metadata));

    expect($this->provider->getConditionsFor($cart))->toBeEmpty();
});

it('applies a percentage cap at the explicit grand total target base', function (): void {
    config()->set('vouchers.stacking.rules', []);

    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['GRAND50']]);
    $cart->add('cap-item', 'Cap item', 10000, 1);
    $cart->addShipping('Standard Shipping', 2000, null, 'standard');

    $voucher = VoucherData::fromArray([
        ...createVoucherData(code: 'GRAND50', type: VoucherType::Percentage, value: 5000, maxDiscount: 5500)->toArray(),
        'target_definition' => [
            'scope' => ConditionScope::CART->value,
            'phase' => ConditionPhase::GRAND_TOTAL->value,
            'application' => ConditionApplication::AGGREGATE->value,
        ],
    ]);

    $this->validator->shouldReceive('validate')
        ->with('GRAND50', $cart)
        ->once()
        ->andReturn(createValidValidationResult($voucher));

    $conditions = $this->provider->getConditionsFor($cart);
    $cart->addCondition($conditions[0]);

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->getValue())->toBe('-50%')
        ->and($conditions[0]->getMaxDiscount())->toBe(5500)
        ->and($conditions[0]->getTargetDefinition()->phase)->toBe(ConditionPhase::GRAND_TOTAL)
        ->and($cart->total()->getAmount())->toBe(6500);
});

it('keeps a fixed voucher value truthful instead of precomputing it from the current base', function (): void {
    config()->set('vouchers.stacking.rules', []);

    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['SHIPFIXED']]);
    $cart->add('shipping-fixed-item', 'Shipping fixed item', 10000, 1);
    $cart->addShipping('Standard Shipping', 2000, null, 'standard');

    $voucher = VoucherData::fromArray([
        ...createVoucherData(code: 'SHIPFIXED', type: VoucherType::Fixed, value: 11000)->toArray(),
        'target_definition' => [
            'scope' => ConditionScope::CART->value,
            'phase' => ConditionPhase::SHIPPING->value,
            'application' => ConditionApplication::AGGREGATE->value,
        ],
    ]);

    $this->validator->shouldReceive('validate')
        ->with('SHIPFIXED', $cart)
        ->once()
        ->andReturn(createValidValidationResult($voucher));

    $conditions = $this->provider->getConditionsFor($cart);

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->getValue())->toBe('-11000')
        ->and($conditions[0]->getMaxDiscount())->toBeNull();
});

it('recalculates a capped provider condition against the current base after cart changes', function (): void {
    config()->set('vouchers.stacking.rules', []);

    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['RECALC10']]);
    $cart->add('recalc-item', 'Recalc item', 5000, 1);

    $voucher = createVoucherData(code: 'RECALC10', type: VoucherType::Percentage, value: 1000, maxDiscount: 1000);

    $this->validator->shouldReceive('validate')
        ->with('RECALC10', $cart)
        ->zeroOrMoreTimes()
        ->andReturn(createValidValidationResult($voucher));

    $first = $this->provider->getConditionsFor($cart)[0];
    $providerCondition = $first->with([
        'attributes' => [
            ...$first->getAttributes(),
            '__provider' => VoucherConditionProvider::class,
        ],
    ]);

    $cart->addCondition($providerCondition);
    expect($cart->subtotal()->getAmount())->toBe(4500)
        ->and($this->provider->getConditionsFor($cart)[0]->getValue())->toBe('-10%');

    $cart->add('recalc-extra', 'Recalc extra', 10000, 1);

    $conditions = $this->provider->getConditionsFor($cart);

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->getValue())->toBe('-10%')
        ->and($conditions[0]->getMaxDiscount())->toBe(1000)
        ->and($cart->subtotal()->getAmount())->toBe(14000);
});

it('does not double-count a provider-owned condition when evaluating stacking', function (): void {
    config()->set('vouchers.stacking.rules', [['type' => 'max_vouchers', 'value' => 1]]);

    $cart = createCartForVoucherConditionTest(['voucher_codes' => ['FIRST10']]);
    $cart->add('stack-provider-item', 'Stack provider item', 10000, 1);

    $first = createVoucherData(id: 'first-provider', code: 'FIRST10');
    $second = createVoucherData(id: 'second-provider', code: 'SECOND10');

    $this->validator->shouldReceive('validate')
        ->with('FIRST10', $cart)
        ->once()
        ->andReturn(createValidValidationResult($first));

    $condition = $this->provider->getConditionsFor($cart)[0];
    $cart->addCondition($condition->with([
        'attributes' => [...$condition->getAttributes(), '__provider' => VoucherConditionProvider::class],
    ]));

    $cart->setMetadata('voucher_codes', ['FIRST10', 'SECOND10']);

    $this->validator->shouldReceive('validate')
        ->with('FIRST10', $cart)
        ->once()
        ->andReturn(createValidValidationResult($first));

    $this->validator->shouldReceive('validate')
        ->with('SECOND10', $cart)
        ->once()
        ->andReturn(createValidValidationResult($second));

    $conditions = $this->provider->getConditionsFor($cart);

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->getName())->toBe('voucher_FIRST10');
});
