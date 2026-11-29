<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Data\RewardCouponGrant;
use AIArmada\Rewards\Data\RewardCouponTerms;
use AIArmada\Rewards\Drivers\VouchersRewardBenefitCouponFulfillment;
use AIArmada\Rewards\Enums\RewardBenefitGrantStatus;
use AIArmada\Rewards\Exceptions\RewardCouponRevocationRejected;
use AIArmada\Rewards\Features\Benefits\Actions\FulfillRewardBenefitAction;
use AIArmada\Rewards\Features\Benefits\Actions\RevokeRewardBenefitGrantAction;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Queries\RewardCouponMapper;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Vouchers\Features\Lifecycle\Actions\CreateVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Actions\RecordVoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Relation::morphMap(['user' => User::class], false);
});

afterEach(function (): void {
    Relation::morphMap([], false);
});

function couponReplayHarness(string $prefix): array
{
    $program = RewardProgram::factory()->create();
    $user = User::factory()->create();

    $item = RewardBenefitItem::factory()->create([
        'program_id' => $program->getKey(),
        'benefit_key' => 'coupon-' . $prefix,
        'title' => 'Coupon benefit',
        'fulfillment_config' => ['voucher' => ['type' => 'fixed', 'value' => 1000, 'currency' => 'MYR']],
        'expires_at' => CarbonImmutable::parse('2027-01-01T00:00:00Z'),
        'capacity' => 10,
    ]);

    $grant = RewardBenefitGrant::factory()->create([
        'grant_key' => 'grant-' . $prefix . '-' . Str::lower(Str::random(6)),
        'item_id' => $item->getKey(),
        'recipient_type' => 'user',
        'recipient_id' => (string) $user->getKey(),
        'status' => RewardBenefitGrantStatus::Reserved,
        'fulfillment_adapter' => 'coupon',
    ]);

    return [$program, $item, $grant->refresh(), $user];
}

it('replays coupon issuance onto one voucher and one wallet claim', function (): void {
    [, $item, $grant, $user] = couponReplayHarness('replay-issue');

    $driver = new VouchersRewardBenefitCouponFulfillment;
    $terms = RewardCouponMapper::terms($item);

    $first = $driver->issue(RewardCouponMapper::grant($grant), $terms, CarbonImmutable::parse('2026-06-20T00:00:00Z'));

    VoucherWallet::query()->delete();

    $second = $driver->issue(RewardCouponMapper::grant($grant), $terms, CarbonImmutable::parse('2026-06-20T00:00:05Z'));

    expect($second)->toBe($first)
        ->and(Voucher::query()->where('code', $first)->count())->toBe(1)
        ->and(VoucherWallet::query()->where('voucher_id', Voucher::query()->where('code', $first)->value('id'))->count())->toBe(1);

    $voucher = Voucher::query()->where('code', $first)->sole();

    expect($voucher->metadata['grant_key'] ?? null)->toBe((string) $grant->grant_key)
        ->and($voucher->metadata['assignee']['id'] ?? null)->toBe((string) $user->getKey())
        ->and((int) $voucher->value)->toBe(1000);
});

it('refuses a coupon code collision with different frozen terms', function (): void {
    [, $item, $grant] = couponReplayHarness('replay-collision');

    $code = VouchersRewardBenefitCouponFulfillment::codeFor(RewardCouponMapper::grant($grant));

    CreateVoucher::run([
        'code' => $code,
        'name' => 'Foreign voucher',
        'type' => 'fixed',
        'value' => 999,
        'currency' => 'MYR',
        'metadata' => ['grant_key' => 'another-grant'],
    ]);

    expect(fn () => (new VouchersRewardBenefitCouponFulfillment)->issue(
        RewardCouponMapper::grant($grant),
        RewardCouponMapper::terms($item),
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'different frozen terms');
});

it('revokes an unused voucher atomically and refuses after a canonical usage', function (): void {
    [, $item, $grant, $user] = couponReplayHarness('replay-revoke');

    $driver = new VouchersRewardBenefitCouponFulfillment;
    $code = $driver->issue(
        RewardCouponMapper::grant($grant),
        RewardCouponMapper::terms($item),
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    RecordVoucherUsage::run($code, Money::MYR(1000), redeemedBy: EloquentRecordReference::fromModel($user), metadata: ['reference' => 'replay-use']);

    expect(fn () => $driver->revoke(new RewardCouponGrant(
        grantKey: (string) $grant->grant_key,
        recipientType: 'user',
        recipientId: (string) $user->getKey(),
        quantity: 1,
        externalReference: $code,
    )))->toThrow(RewardCouponRevocationRejected::class, 'already used');

    expect(Voucher::query()->where('code', $code)->sole()->isExpired())->toBeFalse()
        ->and(VoucherUsage::query()->where('voucher_id', Voucher::query()->where('code', $code)->value('id'))->count())->toBe(1);
});

it('freezes coupon terms and completes a successful issue despite a changed deadline', function (): void {
    [, $item, $grant] = couponReplayHarness('replay-freeze');

    $capturing = new CapturingCouponFulfillment($grant, $item);
    app()->instance(RewardBenefitCouponFulfillment::class, $capturing);

    $issued = FulfillRewardBenefitAction::run(
        $grant,
        ['handoff' => 'counter'],
        'user',
        (string) Str::uuid(),
        'staff',
    );

    expect($issued->status)->toBe(RewardBenefitGrantStatus::Issued)
        ->and($issued->external_ref)->toBe('RB-FROZEN')
        ->and($capturing->terms?->title)->toBe('Coupon benefit')
        ->and($capturing->terms?->fulfillmentConfig['voucher']['value'] ?? null)->toBe(1000)
        ->and($issued->evidence['coupon_terms']['title'] ?? null)->toBe('Coupon benefit');

    expect(DB::table($item->getTable())->where('id', $item->getKey())->value('title'))->toBe('Mutated after claim');
});

it('refuses coupon fulfillment inside an outer transaction before the adapter runs', function (): void {
    [, $item, $grant] = couponReplayHarness('replay-nested');

    $capturing = new CapturingCouponFulfillment($grant, $item);
    app()->instance(RewardBenefitCouponFulfillment::class, $capturing);

    expect(fn () => DB::transaction(function () use ($grant): void {
        FulfillRewardBenefitAction::run(
            $grant,
            ['handoff' => 'counter'],
            'user',
            (string) Str::uuid(),
            'staff',
        );
    }))->toThrow(InvalidArgumentException::class, 'outside a database transaction');

    expect($capturing->issued)->toBeFalse()
        ->and($grant->refresh()->status)->toBe(RewardBenefitGrantStatus::Reserved);
});

final class CapturingCouponFulfillment implements RewardBenefitCouponFulfillment
{
    public ?RewardCouponTerms $terms = null;

    public bool $issued = false;

    public function __construct(
        private readonly RewardBenefitGrant $grant,
        private readonly RewardBenefitItem $item,
    ) {}

    public function issue(RewardCouponGrant $grant, RewardCouponTerms $item, CarbonImmutable $decided): string
    {
        $this->terms = $item;
        $this->issued = true;

        DB::table($this->item->getTable())->where('id', $this->item->getKey())->update([
            'title' => 'Mutated after claim',
            'expires_at' => CarbonImmutable::now('UTC')->subDay()->toDateTimeString(),
        ]);

        return 'RB-FROZEN';
    }

    public function assertCanonicalUsage(RewardCouponGrant $grant, array $useEvidence): void {}

    public function assertRevocable(RewardCouponGrant $grant): void {}

    public function revoke(RewardCouponGrant $grant): void {}
}

it('releases a rejected coupon revocation claim instead of stranding revoking', function (): void {
    [, $item, $grant, $user] = couponReplayHarness('replay-revoke-rejected');

    $driver = new VouchersRewardBenefitCouponFulfillment;
    app()->instance(RewardBenefitCouponFulfillment::class, $driver);

    $code = $driver->issue(
        RewardCouponMapper::grant($grant),
        RewardCouponMapper::terms($item),
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    RecordVoucherUsage::run($code, Money::MYR(1000), redeemedBy: EloquentRecordReference::fromModel($user), metadata: ['reference' => 'rejected-revoke-use']);

    $grant->forceFill([
        'status' => RewardBenefitGrantStatus::Issued,
        'external_ref' => $code,
        'issued_at' => CarbonImmutable::parse('2026-06-20T01:00:00Z'),
    ])->save();

    $staff = (string) Str::uuid();

    expect(fn () => RevokeRewardBenefitGrantAction::run($grant->refresh(), 'user', $staff, 'staff', 'operator-revoke'))
        ->toThrow(RewardCouponRevocationRejected::class, 'already used');

    expect($grant->refresh()->status)->toBe(RewardBenefitGrantStatus::Issued);

    $grant->forceFill(['status' => RewardBenefitGrantStatus::Revoking])->save();

    expect(fn () => RevokeRewardBenefitGrantAction::run($grant->refresh(), 'user', $staff, 'staff', 'operator-retry'))
        ->toThrow(RewardCouponRevocationRejected::class, 'already used');

    $restored = $grant->refresh();

    expect($restored->status)->toBe(RewardBenefitGrantStatus::Issued)
        ->and($restored->evidence['revocation_rejection']['reason'] ?? null)->toContain('already used');
});
