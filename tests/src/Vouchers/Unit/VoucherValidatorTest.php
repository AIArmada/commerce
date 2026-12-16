<?php

declare(strict_types=1);

use AIArmada\Cart\Cart as BaseCart;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\CartIntegration\Api\VoucherValidation as VoucherValidator;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    config()->set('cart.money.default_currency', 'MYR');
});

test('validates valid voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'VALID',
        'name' => 'Valid Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('valid', $cart);

    expect($result->isValid)->toBeTrue();
});

test('validates invalid voucher code', function (): void {
    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('INVALID', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher not found.');
});

test('validates inactive voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'INACTIVE',
        'name' => 'Inactive Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'paused',
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('inactive', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher is paused.');
});

test('validates voucher not started', function (): void {
    $voucher = Voucher::create([
        'code' => 'NOTSTARTED',
        'name' => 'Not Started Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->addDay(),
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('notstarted', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher is not yet available.');
});

test('validates expired voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'EXPIRED',
        'name' => 'Expired Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'expires_at' => now()->subDay(),
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('expired', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher has expired.');
});

test('validates voucher with usage limit reached', function (): void {
    Config::set('vouchers.validation.check_global_limit', true);

    $voucher = Voucher::create([
        'code' => 'LIMITED',
        'name' => 'Limited Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit' => 1,
    ]);

    VoucherUsage::create([
        'voucher_id' => $voucher->id,
        'discount_amount' => 10,
        'currency' => 'MYR',
        'used_at' => now(),
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('limited', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher usage limit has been reached.');
});

test('validates voucher with per-user limit reached', function (): void {
    Config::set('vouchers.validation.check_user_limit', true);

    $user = new class extends Model
    {
        protected $table = 'users';

        public function getMorphClass()
        {
            return 'User';
        }

        public function getKey()
        {
            return '11111111-1111-4111-8111-000000000001';
        }
    };

    Auth::shouldReceive('user')->andReturn($user);

    $voucher = Voucher::create([
        'code' => 'USERLIMIT',
        'name' => 'User Limit Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit_per_user' => 1,
    ]);

    VoucherUsage::create([
        'voucher_id' => $voucher->id,
        'discount_amount' => 10,
        'currency' => 'MYR',
        'used_at' => now(),
        'redeemed_by_id' => '11111111-1111-4111-8111-000000000001',
        'redeemed_by_type' => 'User',
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('userlimit', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('You have already used this voucher the maximum number of times.');
});

test('validates voucher with minimum cart value not met', function (): void {
    Config::set('vouchers.validation.check_min_cart_value', true);

    $voucher = Voucher::create([
        'code' => 'MINCART',
        'name' => 'Min Cart Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'min_cart_value' => 20000,
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 10000];

    $result = $validator->validate('mincart', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toContain('Minimum cart value');
});

test('validates with object cart', function (): void {
    $voucher = Voucher::create([
        'code' => 'OBJCART',
        'name' => 'Object Cart Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'min_cart_value' => 5000,
    ]);

    $cart = new class
    {
        public function getRawSubtotalWithoutConditions()
        {
            return 10000;
        }
    };

    $validator = app(VoucherValidator::class);

    $result = $validator->validate('objcart', $cart);

    expect($result->isValid)->toBeTrue();
});

test('validates voucher with cart condition target definition as no eligibility restriction', function (): void {
    Config::set('vouchers.validation.check_targeting', true);

    Voucher::create([
        'code' => 'CONDTARGET',
        'name' => 'Condition Target Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
        'target_definition' => conditionTargetDefinition('cart@cart_subtotal/aggregate'),
    ]);

    $validator = app(VoucherValidator::class);
    $cart = new BaseCart(new InMemoryStorage, 'condition-target-validator', events: null, eventsEnabled: false);

    $result = $validator->validate('condtarget', $cart);

    expect($result->isValid)->toBeTrue();
});

test('fails closed for targeted vouchers without a live cart', function (): void {
    Config::set('vouchers.validation.check_targeting', true);

    Voucher::create([
        'code' => 'SNAPSHOTTARGET',
        'name' => 'Snapshot Target Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
        'target_definition' => [
            'type' => 'category',
            'categories' => ['electronics'],
        ],
    ]);

    $validator = app(VoucherValidator::class);
    $snapshot = ['total' => 100.0, 'customer_id' => 'snapshot-customer'];

    $result = $validator->validate('snapshottarget', $snapshot);

    expect($result->isValid)->toBeFalse()
        ->and($result->details)->toBe(['targeting_failed' => true]);
});

test('fails closed for unknown non-empty target definition payloads', function (): void {
    Config::set('vouchers.validation.check_targeting', true);

    Voucher::create([
        'code' => 'BADTARGET',
        'name' => 'Bad Target Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
        'target_definition' => [
            'type' => 'category',
            'categories' => ['electronics'],
        ],
    ]);

    $validator = app(VoucherValidator::class);
    $cart = new BaseCart(new InMemoryStorage, 'bad-target-validator', events: null, eventsEnabled: false);

    $result = $validator->validate('badtarget', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->details)->toBe(['targeting_failed' => true]);
});

test('fails closed for invalid cart condition target definition payloads', function (): void {
    Config::set('vouchers.validation.check_targeting', true);

    Voucher::create([
        'code' => 'INVALIDCONDTARGET',
        'name' => 'Invalid Condition Target Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
        'target_definition' => [
            'scope' => 'not-a-scope',
            'phase' => 'cart_subtotal',
            'application' => 'aggregate',
            'targeting' => [
                'mode' => 'all',
                'rules' => [
                    ['type' => 'cart_quantity', 'operator' => '>=', 'value' => 1],
                ],
            ],
        ],
    ]);

    $validator = app(VoucherValidator::class);
    $cart = new BaseCart(new InMemoryStorage, 'invalid-condition-target-validator', events: null, eventsEnabled: false);

    $result = $validator->validate('invalidcondtarget', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->details)->toBe(['targeting_failed' => true]);
});

test('fails closed for malformed targeting payloads', function (array $targetDefinition): void {
    Config::set('vouchers.validation.check_targeting', true);

    Voucher::create([
        'code' => 'MALFORMEDTARGETING',
        'name' => 'Malformed Targeting Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
        'target_definition' => $targetDefinition,
    ]);

    $validator = app(VoucherValidator::class);
    $cart = new BaseCart(new InMemoryStorage, 'malformed-targeting-validator', events: null, eventsEnabled: false);

    $result = $validator->validate('malformedtargeting', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->details)->toBe(['targeting_failed' => true]);
})->with([
    'non-array targeting' => [['targeting' => 'cart_quantity >= 1']],
    'empty explicit targeting' => [['targeting' => []]],
    'null explicit targeting' => [['targeting' => null]],
    'invalid targeting mode' => [[
        'targeting' => [
            'mode' => 'sometimes',
            'rules' => [
                ['type' => 'cart_quantity', 'operator' => '>=', 'value' => 1],
            ],
        ],
    ]],
    'negated malformed date' => [[
        'targeting' => [
            'mode' => 'custom',
            'expression' => ['not' => ['type' => 'date_range', 'operator' => 'between', 'start' => 'not-a-date', 'end' => 'also-not-a-date']],
        ],
    ]],
    'non-scalar targeting mode' => [[
        'targeting' => [
            'mode' => ['all'],
            'rules' => [
                ['type' => 'cart_quantity', 'operator' => '>=', 'value' => 1],
            ],
        ],
    ]],
]);

test('normalizes code with uppercase', function (): void {
    Config::set('vouchers.code.auto_uppercase', true);

    $voucher = Voucher::create([
        'code' => 'LOWERCASE',
        'name' => 'Lowercase Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('   lowercase   ', $cart);

    expect($result->isValid)->toBeTrue();
});

test('normalizes code without uppercase', function (): void {
    Config::set('vouchers.code.auto_uppercase', false);

    $voucher = Voucher::create([
        'code' => 'MixedCase',
        'name' => 'Mixed Case Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $validator = app(VoucherValidator::class);
    $cart = ['total' => 100.0];

    $result = $validator->validate('   MixedCase   ', $cart);

    expect($result->isValid)->toBeTrue();
});

test('rejects customer-limited vouchers for an unidentified guest', function (): void {
    Auth::shouldReceive('user')->andReturn(null);

    $voucher = Voucher::create([
        'code' => 'GUESTLIMIT',
        'name' => 'Customer only',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit_per_user' => 1,
    ]);

    $result = app(VoucherValidator::class)->validate($voucher->code, ['total' => 1000]);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Sign in to use this voucher.');
});

test('rejects a voucher in a different currency from the live cart', function (): void {
    Config::set('cart.money.default_currency', 'USD');

    Voucher::create([
        'code' => 'CURRENCY',
        'name' => 'Currency restricted voucher',
        'type' => VoucherType::Fixed->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $cart = new BaseCart(new InMemoryStorage, 'currency-validator', events: null, eventsEnabled: false);
    $validator = app(VoucherValidator::class);

    $result = $validator->validate('CURRENCY', $cart);

    expect($result->isValid)->toBeFalse()
        ->and($result->reason)->toBe('Voucher currency does not match the cart currency.');

    Config::set('cart.money.default_currency', 'MYR');

    expect($validator->validate('CURRENCY', $cart)->isValid)->toBeTrue()
        ->and($validator->validate('CURRENCY', ['total' => 1000, 'currency' => 'USD'])->isValid)->toBeFalse()
        ->and($validator->validate('CURRENCY', ['total' => 1000, 'currency' => 'MYR'])->isValid)->toBeTrue();
});
