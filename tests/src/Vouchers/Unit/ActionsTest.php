<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Data\WalletClaimData;
use AIArmada\Vouchers\Exceptions\VoucherNotFoundException;
use AIArmada\Vouchers\Features\Lifecycle\Actions\CreateVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Actions\RecordVoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Wallet\Actions\AddVoucherToWallet;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

describe('CreateVoucher Action', function (): void {
    it('creates a voucher with provided data', function (): void {
        $action = app(CreateVoucher::class);

        $voucher = $action->handle([
            'code' => 'TEST20',
            'type' => VoucherType::Percentage,
            'value' => 20,
            'description' => 'Test voucher',
        ]);

        expect($voucher)->toBeInstanceOf(VoucherData::class)
            ->and($voucher->code)->toBe('TEST20')
            ->and($voucher->type)->toBe(VoucherType::Percentage)
            ->and($voucher->value)->toBe(20)
            ->and(Voucher::query()->findOrFail($voucher->id)->code)->toBe('TEST20');
    });

    it('generates a code if not provided', function (): void {
        $action = app(CreateVoucher::class);

        $voucher = $action->handle([
            'type' => VoucherType::Fixed,
            'value' => 1000,
        ]);

        expect($voucher->code)->not->toBeEmpty()
            ->and($voucher->code)->toBeString();
    });

    it('normalizes the code to uppercase', function (): void {
        $action = app(CreateVoucher::class);

        $voucher = $action->handle([
            'code' => 'lowercase-code',
            'type' => VoucherType::Fixed,
            'value' => 500,
        ]);

        expect($voucher->code)->toBe('LOWERCASE-CODE');
    });

    it('creates voucher with all optional fields', function (): void {
        $action = app(CreateVoucher::class);

        $voucher = $action->handle([
            'code' => 'FULL-VOUCHER',
            'type' => VoucherType::Percentage,
            'value' => 15,
            'currency' => 'USD',
            'description' => 'Full featured voucher',
            'usage_limit' => 100,
            'usage_limit_per_user' => 1,
            'min_cart_value' => 5000,
            'max_discount' => 2000,
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'metadata' => ['campaign' => 'summer'],
        ]);

        expect($voucher->currency)->toBe('USD')
            ->and($voucher->usageLimit)->toBe(100)
            ->and($voucher->usageLimitPerUser)->toBe(1)
            ->and($voucher->minCartValue)->toBe(5000)
            ->and($voucher->maxDiscount)->toBe(2000)
            ->and($voucher->metadata)->toBe(['campaign' => 'summer']);
    });

    it('can be run as action', function (): void {
        $voucher = CreateVoucher::run([
            'code' => 'ACTION-TEST',
            'type' => VoucherType::Fixed,
            'value' => 100,
        ]);

        expect($voucher)->toBeInstanceOf(VoucherData::class)
            ->and($voucher->code)->toBe('ACTION-TEST');
    });

    it('persists promotion traceability and compound configuration', function (): void {
        $voucher = CreateVoucher::run([
            'code' => 'ACTION-PROMOTION-LINK',
            'type' => VoucherType::BuyXGetY,
            'value' => 0,
            'promotion_id' => '01920000-0000-7000-8000-000000000701',
            'value_config' => [
                'buy' => ['quantity' => 2],
                'get' => ['quantity' => 1, 'discount' => '100%'],
            ],
        ]);

        expect($voucher->promotionId)->toBe('01920000-0000-7000-8000-000000000701')
            ->and($voucher->valueConfig)->toBe([
                'buy' => ['quantity' => 2],
                'get' => ['quantity' => 1, 'discount' => '100%'],
            ]);
    });

    it('persists affiliate override fields', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'AFF-OVERRIDE-' . uniqid(),
            'name' => 'Affiliate Override',
            'status' => AffiliateActive::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]);

        $program = AffiliateProgram::create([
            'name' => 'Voucher Override Program',
            'status' => ProgramStatus::Active,
            'requires_approval' => false,
            'visibility' => ProgramVisibility::Public,
            'default_commission_rate_basis_points' => 1000,
            'commission_type' => CommissionType::Percentage,
            'cookie_lifetime_days' => 30,
        ]);

        $voucher = CreateVoucher::run([
            'code' => 'ACTION-AFFILIATE-OVERRIDE',
            'type' => VoucherType::Fixed,
            'value' => 100,
            'affiliate_id' => $affiliate->id,
            'affiliate_program_id' => $program->id,
            'affiliate_commission_type' => CommissionType::Fixed,
            'affiliate_commission_value' => 2500,
            'affiliate_upline_levels' => [
                ['level' => 1, 'share' => 0.05],
            ],
        ]);

        expect($voucher->affiliateId)->toBe($affiliate->id)
            ->and($voucher->affiliateProgramId)->toBe($program->id)
            ->and($voucher->affiliateCommissionType)->toBe(CommissionType::Fixed->value)
            ->and($voucher->affiliateCommissionValue)->toBe(2500)
            ->and($voucher->affiliateUplineLevels)->toBe([
                ['level' => 1, 'share' => 0.05],
            ]);
    });

    it('rejects invalid affiliate references even without affiliate owner scoping', function (): void {
        config()->set('affiliates.owner.enabled', false);

        foreach (['affiliate_id', 'affiliate_program_id'] as $field) {
            expect(fn (): VoucherData => CreateVoucher::run([
                'code' => 'ACTION-INVALID-REFERENCE-' . $field,
                'type' => VoucherType::Fixed,
                'value' => 100,
                $field => 'not-a-uuid',
            ]))->toThrow(ValidationException::class);
        }
    });

    it('rejects affiliate program ids outside the current owner scope', function (): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', false);

        $ownerA = User::query()->create([
            'name' => 'Owner A',
            'email' => 'voucher-owner-a@example.com',
            'password' => 'secret',
        ]);

        $ownerB = User::query()->create([
            'name' => 'Owner B',
            'email' => 'voucher-owner-b@example.com',
            'password' => 'secret',
        ]);

        $foreignProgram = OwnerContext::withOwner($ownerB, function (): AffiliateProgram {
            return AffiliateProgram::create([
                'name' => 'Foreign Program',
                'status' => ProgramStatus::Active,
                'requires_approval' => false,
                'visibility' => ProgramVisibility::Public,
                'default_commission_rate_basis_points' => 1000,
                'commission_type' => CommissionType::Percentage,
                'cookie_lifetime_days' => 30,
            ]);
        });

        expect(fn (): VoucherData => OwnerContext::withOwner($ownerA, function () use ($foreignProgram): VoucherData {
            return CreateVoucher::run([
                'code' => 'ACTION-FOREIGN-PROGRAM',
                'type' => VoucherType::Fixed,
                'value' => 100,
                'affiliate_program_id' => $foreignProgram->id,
            ]);
        }))->toThrow(ValidationException::class);
    });

    it('overrides forged owner payload when owner context is resolved', function (): void {
        config()->set('vouchers.owner.enabled', true);
        config()->set('vouchers.owner.auto_assign_on_create', true);

        $resolvedOwner = User::factory()->create();

        app()->singleton(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($resolvedOwner) implements OwnerResolverInterface
        {
            public function __construct(private readonly Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        $voucher = CreateVoucher::run([
            'code' => 'ACTION-OWNER-ENFORCED',
            'type' => VoucherType::Fixed,
            'value' => 100,
            'owner_type' => 'forged-owner-type',
            'owner_id' => 'forged-owner-id',
        ]);

        expect($voucher->ownerType)->toBe($resolvedOwner->getMorphClass())
            ->and((string) $voucher->ownerId)->toBe((string) $resolvedOwner->getKey());
    });
});

describe('AddVoucherToWallet Action', function (): void {
    it('adds voucher to wallet', function (): void {
        $voucher = Voucher::create([
            'code' => 'WALLET-TEST',
            'name' => 'Wallet Test Voucher',
            'type' => VoucherType::Fixed,
            'value' => 500,
            'status' => 'active',
        ]);

        $owner = new class extends Model
        {
            public $exists = true;

            protected $table = 'users';

            public function getKey(): string
            {
                return '01920000-0000-7000-8000-000000000702';
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        $action = app(AddVoucherToWallet::class);
        $wallet = $action->handle('WALLET-TEST', EloquentRecordReference::fromModel($owner));

        expect($wallet)->toBeInstanceOf(WalletClaimData::class)
            ->and($wallet->voucherId)->toBe($voucher->id)
            ->and($wallet->holderType)->toBe('user')
            ->and($wallet->holderId)->toBe('01920000-0000-7000-8000-000000000702');
    });

    it('throws exception for non-existent voucher', function (): void {
        $owner = new class extends Model
        {
            public $exists = true;

            protected $table = 'users';

            public function getKey(): string
            {
                return 'user-789';
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        $action = app(AddVoucherToWallet::class);
        $action->handle('NON-EXISTENT', EloquentRecordReference::fromModel($owner));
    })->throws(VoucherNotFoundException::class);

    it('adds wallet entry with metadata', function (): void {
        $voucher = Voucher::create([
            'code' => 'META-TEST',
            'name' => 'Meta Test Voucher',
            'type' => VoucherType::Percentage,
            'value' => 10,
            'status' => 'active',
        ]);

        $owner = new class extends Model
        {
            public $exists = true;

            protected $table = 'users';

            public function getKey(): string
            {
                return '01920000-0000-7000-8000-000000000703';
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        $action = app(AddVoucherToWallet::class);
        $wallet = $action->handle('META-TEST', EloquentRecordReference::fromModel($owner), ['source' => 'signup']);

        expect($wallet->metadata)->toBe(['source' => 'signup']);
    });

    it('normalizes code before lookup', function (): void {
        $voucher = Voucher::create([
            'code' => 'NORMALIZE-TEST',
            'name' => 'Normalize Test Voucher',
            'type' => VoucherType::Fixed,
            'value' => 100,
            'status' => 'active',
        ]);

        $owner = new class extends Model
        {
            public $exists = true;

            protected $table = 'users';

            public function getKey(): string
            {
                return '01920000-0000-7000-8000-000000000704';
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        $action = app(AddVoucherToWallet::class);
        $wallet = $action->handle('  normalize-test  ', EloquentRecordReference::fromModel($owner));

        expect($wallet->voucherId)->toBe($voucher->id);
    });
});

describe('RecordVoucherUsage Action', function (): void {
    it('records voucher usage', function (): void {
        $voucher = Voucher::create([
            'code' => 'USAGE-TEST',
            'name' => 'Usage Test Voucher',
            'type' => VoucherType::Fixed,
            'value' => 500,
            'status' => 'active',
        ]);

        $action = new RecordVoucherUsage;
        $usage = $action->handle(
            'USAGE-TEST',
            Money::MYR(500)
        );

        expect($usage)->toBeInstanceOf(VoucherUsageData::class)
            ->and($usage->voucherId)->toBe($voucher->id)
            ->and($usage->discountAmount)->toBe(500)
            ->and($usage->currency)->toBe('MYR');

        $voucher->refresh();
        expect($voucher->applied_count)->toBe(0);
    });

    it('records usage with redeemed by user', function (): void {
        $voucher = Voucher::create([
            'code' => 'REDEEM-USER',
            'name' => 'Redeem User Voucher',
            'type' => VoucherType::Percentage,
            'value' => 10,
            'status' => 'active',
        ]);

        $user = new class extends Model
        {
            public $exists = true;

            protected $table = 'users';

            public function getKey(): string
            {
                return '01920000-0000-7000-8000-000000000705';
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        $action = new RecordVoucherUsage;
        $usage = $action->handle(
            'REDEEM-USER',
            Money::MYR(1000),
            'mobile_app',
            ['order_id' => 'order-123'],
            EloquentRecordReference::fromModel($user),
            'Applied during checkout'
        );

        expect($usage->channel)->toBe('mobile_app')
            ->and($usage->metadata)->toBe(['order_id' => 'order-123'])
            ->and($usage->redeemedByType)->toBe('user')
            ->and($usage->redeemedById)->toBe('01920000-0000-7000-8000-000000000705')
            ->and($usage->notes)->toBe('Applied during checkout');
    });

    it('throws exception for non-existent voucher', function (): void {
        $action = new RecordVoucherUsage;
        $action->handle('NON-EXISTENT-USAGE', Money::MYR(100));
    })->throws(VoucherNotFoundException::class);

    it('accepts exact voucher identifier', function (): void {
        $voucher = Voucher::create([
            'code' => 'PRELOAD-USAGE',
            'name' => 'Preload Usage Voucher',
            'type' => VoucherType::Fixed,
            'value' => 200,
            'status' => 'active',
            'applied_count' => 5,
        ]);

        $action = new RecordVoucherUsage;
        $usage = $action->handle(
            'PRELOAD-USAGE',
            Money::MYR(200),
            null,
            null,
            null,
            null,
            $voucher->id
        );

        expect($usage->voucherId)->toBe($voucher->id);

        $voucher->refresh();
        expect($voucher->applied_count)->toBe(5);
    });
});
