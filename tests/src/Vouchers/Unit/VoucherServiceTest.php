<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Exceptions\VoucherNotFoundException;
use AIArmada\Vouchers\Exceptions\VoucherUsageLimitException;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherLookupInvalidation;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Persistence\VoucherLookupCache;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

test('voucher service can find voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'FINDME',
        'name' => 'Find Me',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $found = $service->find('findme');

    expect($found)->toBeInstanceOf(VoucherData::class)
        ->and($found->code)->toBe('FINDME')
        ->and($service->findOrFail('findme'))->toBeInstanceOf(VoucherData::class)
        ->and($service->findOrFail('findme')->code)->toBe('FINDME');
});

test('voucher service find returns null for non-existent', function (): void {
    $service = app(VoucherService::class);

    $found = $service->find('nonexistent');

    expect($found)->toBeNull();
    expect(fn () => $service->findOrFail('nonexistent'))->toThrow(VoucherNotFoundException::class);
});

test('voucher lookup can be refreshed after an out-of-band provider update', function (): void {
    $voucher = Voucher::create([
        'code' => 'CACHEME',
        'name' => 'Before update',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    expect($service->find('cacheme')?->name)->toBe('Before update');

    DB::table($voucher->getTable())
        ->where('id', $voucher->getKey())
        ->update(['name' => 'After update']);

    expect($service->find('cacheme')?->name)->toBe('Before update');

    $service->invalidate('cacheme');

    expect($service->find('cacheme')?->name)->toBe('After update');
});

test('voucher lookup cache keeps owner and global scopes separate', function (): void {
    $cache = app(VoucherLookupCache::class);
    $ownerA = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'test-owner';
        }

        public function getKey(): string
        {
            return 'owner-a';
        }
    };
    $ownerB = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'test-owner';
        }

        public function getKey(): string
        {
            return 'owner-b';
        }
    };
    $ownerVoucher = VoucherData::fromArray([
        'id' => 'owner-a-voucher',
        'code' => 'SHARED-CODE',
        'name' => 'Owner A',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);
    $otherOwnerVoucher = VoucherData::fromArray([
        'id' => 'owner-b-voucher',
        'code' => 'SHARED-CODE',
        'name' => 'Owner B',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);
    $globalVoucher = VoucherData::fromArray([
        'id' => 'global-voucher',
        'code' => 'SHARED-CODE',
        'name' => 'Global',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    expect($cache->remember('SHARED-CODE', $ownerA, false, fn (): VoucherData => $ownerVoucher)?->name)
        ->toBe('Owner A')
        ->and($cache->remember('SHARED-CODE', $ownerB, false, fn (): VoucherData => $otherOwnerVoucher)?->name)
        ->toBe('Owner B')
        ->and($cache->remember('SHARED-CODE', $ownerA, false, fn (): VoucherData => $otherOwnerVoucher)?->name)
        ->toBe('Owner A')
        ->and($cache->remember('SHARED-CODE', null, false, fn (): VoucherData => $globalVoucher)?->name)
        ->toBe('Global');

    config()->set('vouchers.owner.enabled', true);

    app(VoucherLookupInvalidation::class)->forgetIdentity('SHARED-CODE', 'test-owner', 'owner-a', DB::connection()->getName());

    expect($cache->remember('SHARED-CODE', $ownerA, false, fn (): VoucherData => $otherOwnerVoucher)?->name)
        ->toBe('Owner B')
        ->and($cache->remember('SHARED-CODE', $ownerB, false, fn (): VoucherData => $ownerVoucher)?->name)
        ->toBe('Owner B')
        ->and($cache->remember('SHARED-CODE', null, false, fn (): VoucherData => $ownerVoucher)?->name)
        ->toBe('Global');
});

test('voucher model writes invalidate cached lookups automatically', function (): void {
    $voucher = Voucher::create([
        'code' => 'AUTOCLEAR',
        'name' => 'Before model update',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    expect($service->find('autoclear')?->name)->toBe('Before model update');

    $voucher->update(['name' => 'After model update']);

    expect($service->find('autoclear')?->name)->toBe('After model update');
});

test('voucher code changes invalidate both old and new lookup keys', function (): void {
    $voucher = Voucher::create([
        'code' => 'OLDCODE',
        'name' => 'Code Change',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    expect($service->find('oldcode')?->name)->toBe('Code Change');

    $voucher->update(['code' => 'NEWCODE']);

    expect($service->find('oldcode'))->toBeNull()
        ->and($service->find('newcode')?->name)->toBe('Code Change');
});

test('voucher deletes invalidate cached lookups', function (): void {
    $voucher = Voucher::create([
        'code' => 'DELETECACHE',
        'name' => 'Delete Cache',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    expect($service->find('deletecache'))->not->toBeNull();

    $voucher->delete();

    expect($service->find('deletecache'))->toBeNull();
});

test('voucher creates invalidate a stale key left by an out-of-band delete', function (): void {
    $voucher = Voucher::create([
        'code' => 'RECREATECACHE',
        'name' => 'Before recreate',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    expect($service->find('recreatecache')?->name)->toBe('Before recreate');

    DB::table($voucher->getTable())
        ->where('id', $voucher->getKey())
        ->delete();

    Voucher::create([
        'code' => 'RECREATECACHE',
        'name' => 'After recreate',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    expect($service->find('recreatecache')?->name)->toBe('After recreate');
});

test('voucher service can create voucher', function (): void {
    $service = app(VoucherService::class);

    $data = [
        'code' => 'CREATE',
        'name' => 'Create Test',
        'type' => 'percentage',
        'value' => 15,
        'currency' => 'MYR',
    ];

    $created = $service->create($data);

    expect($created)->toBeInstanceOf(VoucherData::class)
        ->and($created->code)->toBe('CREATE')
        ->and($created->name)->toBe('Create Test');
});

test('voucher service can update voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'UPDATE',
        'name' => 'Update Test',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $updated = $service->update('update', ['name' => 'Updated Name', 'code' => 'UPDATED']);

    expect($updated)->toBeInstanceOf(VoucherData::class)
        ->and($updated->name)->toBe('Updated Name')
        ->and($updated->code)->toBe('UPDATED');
});

test('voucher service can delete voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'DELETE',
        'name' => 'Delete Test',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $deleted = $service->delete('delete');

    expect($deleted)->toBeTrue()
        ->and($service->find('delete'))->toBeNull();
});

test('voucher service delete returns false for non-existent', function (): void {
    $service = app(VoucherService::class);

    $deleted = $service->delete('nonexistent');

    expect($deleted)->toBeFalse();
});

test('voucher service redeem records fixed discount amount', function (): void {
    $voucher = Voucher::create([
        'code' => 'REDEEMFIXED',
        'name' => 'Redeem Fixed',
        'type' => 'fixed',
        'value' => 500,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $order = Order::factory()->create([
        'order_number' => 'ORD-REDEEM-123',
        'subtotal' => 10000,
        'discount_total' => 500,
        'grand_total' => 9500,
        'currency' => 'MYR',
    ]);

    $service->redeem('redeemfixed', (string) $order->id);

    $usage = VoucherUsage::where('voucher_id', $voucher->id)->first()?->load('redeemedBy');

    expect($usage)->not->toBeNull()
        ->and($usage?->discount_amount)->toBe(500)
        ->and($usage?->currency)->toBe('MYR')
        ->and($usage?->channel)->toBe('checkout')
        ->and($usage?->redeemed_by_id)->toBe($order->customer_id)
        ->and($usage?->metadata)->toMatchArray([
            'order_id' => (string) $order->id,
            'order_number' => 'ORD-REDEEM-123',
            'subtotal' => 10000,
            'discount_total' => 500,
            'grand_total' => 9500,
        ])
        ->and($usage?->redeemed_by_type)->toBe($order->customer_type);
});

test('voucher service redeem records the allocated checkout discount and voucher currency', function (): void {
    $voucher = Voucher::create([
        'code' => 'REDEEMALLOCATED',
        'name' => 'Redeem Allocated',
        'type' => 'fixed',
        'value' => 500,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);
    $order = Order::factory()->create([
        'order_number' => 'ORD-REDEEM-ALLOCATED',
        'subtotal' => 10000,
        'discount_total' => 300,
        'grand_total' => 9700,
        'currency' => 'USD',
    ]);

    $service->redeem('redeemallocated', (string) $order->id, 300, 'USD');

    $usage = VoucherUsage::where('voucher_id', $voucher->id)->first();

    expect($usage)->not->toBeNull()
        ->and($usage?->discount_amount)->toBe(300)
        ->and($usage?->currency)->toBe('USD');
});

test('voucher service redeem derives the percentage discount from the order subtotal and honors the cap', function (?int $cap, int $expected): void {
    $voucher = Voucher::create([
        'code' => 'REDEEMPCT',
        'name' => 'Redeem Percentage',
        'type' => 'percentage',
        'value' => 1000,
        'max_discount' => $cap,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);
    $order = Order::factory()->create([
        'order_number' => 'ORD-REDEEM-PCT',
        'subtotal' => 10000,
        'discount_total' => 1000,
        'grand_total' => 9000,
        'currency' => 'MYR',
    ]);

    $service->redeem('redeempct', (string) $order->id);

    $usage = VoucherUsage::where('voucher_id', $voucher->id)->first();

    expect($usage)->not->toBeNull()
        ->and($usage?->discount_amount)->toBe($expected)
        ->and($usage?->currency)->toBe('MYR');
})->with([
    'uncapped' => [null, 1000],
    'capped' => [400, 400],
]);

test('voucher service redeem prefers the supplied amount for percentage vouchers', function (): void {
    $voucher = Voucher::create([
        'code' => 'REDEEMPCTALLOC',
        'name' => 'Redeem Percentage Allocated',
        'type' => 'percentage',
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);
    $order = Order::factory()->create([
        'order_number' => 'ORD-REDEEM-PCT-ALLOC',
        'subtotal' => 10000,
        'discount_total' => 250,
        'grand_total' => 9750,
        'currency' => 'MYR',
    ]);

    $service->redeem('redeempctalloc', (string) $order->id, 250, 'MYR');

    $usage = VoucherUsage::where('voucher_id', $voucher->id)->first();

    expect($usage)->not->toBeNull()
        ->and($usage?->discount_amount)->toBe(250);
});

test('voucher service get remaining uses', function (): void {
    $voucher = Voucher::create([
        'code' => 'REMAIN',
        'name' => 'Remain',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit' => 5,
    ]);

    $service = app(VoucherService::class);

    expect($service->getRemainingUses('remain'))->toBe(5);
});

test('voucher service get remaining uses returns 0 for non-existent', function (): void {
    $service = app(VoucherService::class);

    expect($service->getRemainingUses('nonexistent'))->toBe(0);
});

test('voucher service get usage history', function (): void {
    $voucher = Voucher::create([
        'code' => 'HISTORY',
        'name' => 'History',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $service->recordUsage($voucher->code, Money::MYR(250), metadata: ['idempotency_key' => 'history-1']);

    $history = $service->getUsageHistory('history');

    expect($history)->toHaveCount(1)
        ->and($history[0])->toBeInstanceOf(VoucherUsageData::class)
        ->and($history[0]->voucherId)->toBe($voucher->id)
        ->and($history[0]->discountAmount)->toBe(250)
        ->and($history[0]->currency)->toBe('MYR');
});

test('voucher service get usage history returns empty for non-existent', function (): void {
    $service = app(VoucherService::class);

    $history = $service->getUsageHistory('nonexistent');

    expect($history)->toBe([]);
});

test('voucher service normalize code with uppercase', function (): void {
    Config::set('vouchers.code.auto_uppercase', true);

    $service = app(VoucherService::class);

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('normalizeCode');

    expect($method->invoke($service, ' lowercase '))->toBe('LOWERCASE');
});

test('voucher service normalize code without uppercase', function (): void {
    Config::set('vouchers.code.auto_uppercase', false);

    $service = app(VoucherService::class);

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('normalizeCode');

    expect($method->invoke($service, ' lowercase '))->toBe('lowercase');
});

test('voucher service release clears all reservation cache keys for voucher', function (): void {
    $voucher = Voucher::create([
        'code' => 'RESERVECLR',
        'name' => 'Reservation Clear',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $service->reserve('RESERVECLR', 'session-a');
    $service->reserve('RESERVECLR', 'session-b');

    $reservationA = Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-a");
    $reservationB = Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-b");
    $sessionsIndex = Cache::store('voucher-reservations')->get("voucher_reservation_sessions:{$voucher->id}");

    expect($reservationA)->toBeArray()
        ->and($reservationB)->toBeArray()
        ->and($sessionsIndex)->toHaveKeys(['session-a', 'session-b']);

    $service->release('RESERVECLR');

    expect(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-a"))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-b"))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation_sessions:{$voucher->id}"))->toBeNull();
});

test('it releases only one session when session id is provided', function (): void {
    $voucher = Voucher::create([
        'code' => 'RELEASESNGL',
        'name' => 'Release Single Session',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);

    $service->reserve('RELEASESNGL', 'session-a');
    $service->reserve('RELEASESNGL', 'session-b');

    $service->release('RELEASESNGL', 'session-a');

    expect(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-a"))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-b"))->toBeArray()
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation_sessions:{$voucher->id}"))->not->toHaveKey('session-a')
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation_sessions:{$voucher->id}"))->toHaveKey('session-b');
});

test('it creates only one usage on duplicate commit', function (): void {
    $voucher = Voucher::create([
        'code' => 'DUPREDEEM',
        'name' => 'Duplicate Redeem',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit' => 1,
    ]);

    $service = app(VoucherService::class);

    $order = Order::factory()->create([
        'order_number' => 'ORD-DUP-123',
        'subtotal' => 10000,
        'discount_total' => 1000,
        'grand_total' => 9000,
        'currency' => 'MYR',
    ]);

    $service->redeem('dupredeem', (string) $order->id);

    expect(VoucherUsage::where('voucher_id', $voucher->id)->count())->toBe(1);

    try {
        $service->redeem('dupredeem', (string) $order->id);
    } catch (VoucherUsageLimitException) {
    }

    expect(VoucherUsage::where('voucher_id', $voucher->id)->count())->toBe(1);
});

test('checkout enforces a voucher limit against the customer rather than individual orders', function (): void {
    $customer = User::create([
        'name' => 'Voucher customer',
        'email' => 'voucher-customer@example.test',
        'password' => 'secret',
    ]);
    $voucher = Voucher::create([
        'code' => 'CUSTOMERLIMIT',
        'name' => 'Customer limit',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit_per_user' => 1,
    ]);

    $orders = Order::factory()->count(2)->create([
        'customer_type' => $customer->getMorphClass(),
        'customer_id' => $customer->getKey(),
        'currency' => 'MYR',
    ]);

    $service = app(VoucherService::class);
    $service->redeem($voucher->code, (string) $orders[0]->getKey(), 100, 'MYR');

    expect(fn () => $service->redeem($voucher->code, (string) $orders[1]->getKey(), 100, 'MYR'))
        ->toThrow(VoucherUsageLimitException::class);

    expect($voucher->usages()->sole()->redeemed_by_id)->toBe((string) $customer->getKey());
});

test('checkout rejects negative discounts and unknown currencies instead of silently coercing them', function (): void {
    $voucher = Voucher::create([
        'code' => 'STRICTREDEEM',
        'name' => 'Strict redemption',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
    ]);
    $order = Order::factory()->create(['currency' => 'MYR']);
    $service = app(VoucherService::class);

    expect(fn () => $service->redeem($voucher->code, (string) $order->getKey(), -1, 'MYR'))
        ->toThrow(ValidationException::class);
    expect(fn () => $service->redeem($voucher->code, (string) $order->getKey(), 100, 'ZZZ'))
        ->toThrow(ValidationException::class);
    expect($voucher->usages()->count())->toBe(0);
});

test('voucher reservations resolve the current identity without using the lookup cache', function (): void {
    $voucher = Voucher::create([
        'code' => 'RESERVE-FRESH',
        'name' => 'Reservation identity',
        'type' => 'fixed',
        'value' => 500,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $service = app(VoucherService::class);
    expect($service->find($voucher->code)?->id)->toBe($voucher->id);

    DB::table($voucher->getTable())->where('id', $voucher->id)->update(['code' => 'RESERVE-RENAMED']);

    expect(fn () => $service->reserve('RESERVE-FRESH', 'session-old'))
        ->toThrow(VoucherNotFoundException::class);

    $service->reserve('RESERVE-RENAMED', 'session-current');

    expect(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-old"))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get("voucher_reservation:{$voucher->id}:session-current"))->toBeArray();
});

test('voucher catalog lookup does not aggregate unrelated usage rows', function (): void {
    config(['vouchers.cache.lookup_ttl' => 0]);

    $voucher = Voucher::create([
        'code' => 'CATALOG-QUERY',
        'name' => 'Catalog query',
        'type' => 'fixed',
        'value' => 500,
        'currency' => 'MYR',
        'status' => 'active',
        'usage_limit' => 5,
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $found = app(VoucherService::class)->find($voucher->code);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($found?->id)->toBe($voucher->id)
        ->and($queries)->toHaveCount(1)
        ->and(mb_strtolower($queries[0]['query']))->not->toContain('usages_count');
});

test('partitions a shared global voucher reservation and release by effective owner', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'vouchers.owner.include_global' => true,
    ]);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $voucher = OwnerContext::withOwner(null, fn (): Voucher => Voucher::create([
        'code' => 'SHARED-OWNER-RESERVE',
        'name' => 'Shared Owner Reserve',
        'type' => 'percentage',
        'value' => 10,
        'currency' => 'MYR',
        'status' => 'active',
    ]));

    $service = app(VoucherService::class);
    $ownerKeyA = OwnerScopeKey::forOwner($ownerA);
    $ownerKeyB = OwnerScopeKey::forOwner($ownerB);
    $keyA = "voucher_reservation:{$ownerKeyA}:{$voucher->id}:shared-session";
    $keyB = "voucher_reservation:{$ownerKeyB}:{$voucher->id}:shared-session";
    $sessionsKeyA = "voucher_reservation_sessions:{$ownerKeyA}:{$voucher->id}";
    $sessionsKeyB = "voucher_reservation_sessions:{$ownerKeyB}:{$voucher->id}";

    OwnerContext::withOwner($ownerA, fn () => $service->reserve($voucher->code, 'shared-session'));
    OwnerContext::withOwner($ownerB, fn () => $service->reserve($voucher->code, 'shared-session'));

    expect(Cache::store('voucher-reservations')->get($keyA))->toBeArray()
        ->and(Cache::store('voucher-reservations')->get($keyB))->toBeArray()
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyA))->toHaveKey('shared-session')
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyB))->toHaveKey('shared-session')
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyA)['shared-session'])->toBeGreaterThan(now()->getTimestamp());

    OwnerContext::withOwner($ownerA, fn () => $service->release($voucher->code));

    expect(Cache::store('voucher-reservations')->get($keyA))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyA))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get($keyB))->toBeArray()
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyB))->toHaveKey('shared-session');

    OwnerContext::withOwner($ownerB, fn () => $service->release($voucher->code, 'shared-session'));

    expect(Cache::store('voucher-reservations')->get($keyB))->toBeNull()
        ->and(Cache::store('voucher-reservations')->get($sessionsKeyB))->toBeNull();
});
