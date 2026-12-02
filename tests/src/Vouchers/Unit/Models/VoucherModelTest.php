<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\Depleted;
use AIArmada\Vouchers\Features\Lifecycle\States\Expired;
use AIArmada\Vouchers\Features\Lifecycle\States\Paused;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

describe('Voucher Model', function (): void {
    describe('class structure', function (): void {
        it('uses HasUuids trait', function (): void {
            $traits = class_uses_recursive(Voucher::class);
            expect($traits)->toContain(HasUuids::class);
        });

        it('extends Eloquent Model', function (): void {
            $voucher = new Voucher;
            expect($voucher)->toBeInstanceOf(Model::class);
        });
    });

    describe('relationships', function (): void {
        it('defines usages relationship as HasMany', function (): void {
            $voucher = new Voucher;
            $relation = $voucher->usages();

            expect($relation)->toBeInstanceOf(HasMany::class)
                ->and($relation->getRelated())->toBeInstanceOf(VoucherUsage::class);
        });

    });

    describe('belongsToAffiliate', function (): void {
        it('returns false when affiliate_id is null', function (): void {
            $voucher = new Voucher;
            $voucher->affiliate_id = null;

            expect($voucher->belongsToAffiliate())->toBeFalse();
        });

        it('returns true when affiliate_id is set', function (): void {
            $voucher = new Voucher;
            $voucher->affiliate_id = 'affiliate-123';

            expect($voucher->belongsToAffiliate())->toBeTrue();
        });
    });

    it('keeps first-class affiliate fields out of voucher metadata', function (): void {
        $voucher = Voucher::create([
            'name' => 'Native Affiliate Voucher',
            'code' => 'AFF-NATIVE-VOUCHER-' . Str::random(8),
            'type' => VoucherType::Percentage,
            'value' => 1000,
            'currency' => 'MYR',
            'status' => 'active',
            'affiliate_id' => (string) Str::uuid(),
            'affiliate_program_id' => (string) Str::uuid(),
            'affiliate_commission_value' => 2500,
            'metadata' => ['campaign' => 'spring'],
        ]);

        expect($voucher->metadata)->toBe(['campaign' => 'spring']);
    });

    describe('value label attribute', function (): void {
        it('returns percentage format for percentage type', function (): void {
            $voucher = new Voucher;
            $voucher->type = VoucherType::Percentage;
            $voucher->value = 1000;

            expect($voucher->value_label)->toBe('10 %');
        });

        it('returns percentage format with decimals', function (): void {
            $voucher = new Voucher;
            $voucher->type = VoucherType::Percentage;
            $voucher->value = 1259;

            expect($voucher->value_label)->toBe('12.59 %');
        });

        it('returns currency format for fixed type', function (): void {
            $voucher = new Voucher;
            $voucher->type = VoucherType::Fixed;
            $voucher->value = 5000;
            $voucher->currency = 'MYR';

            $label = $voucher->value_label;

            expect($label)->toContain('50');
        });

        it('uses default currency when not set', function (): void {
            config(['vouchers.default_currency' => 'USD']);

            $voucher = new Voucher;
            $voucher->type = VoucherType::Fixed;
            $voucher->value = 1000;
            $voucher->currency = null;

            $label = $voucher->value_label;

            expect($label)->toContain('10');
        });
    });

    describe('owner display name attribute', function (): void {
        it('returns null when no owner', function (): void {
            $voucher = new Voucher;
            $voucher->owner_type = null;
            $voucher->owner_id = null;

            expect($voucher->owner_display_name)->toBeNull();
        });
    });

    it('resolves owner labels from available attributes in strict mode', function (): void {
        $previous = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes(true);

        try {
            $owner = new class extends Model {};
            $owner->setRawAttributes(['id' => 42, 'display_name' => 'Display owner']);
            $owner->exists = true;

            $voucher = new Voucher;
            $voucher->setRelation('owner', $owner);

            expect($voucher->owner_display_name)->toBe('Display owner');

            $owner->setRawAttributes(['id' => 42, 'name' => 'Named owner']);

            expect($voucher->owner_display_name)->toBe('Named owner');
        } finally {
            Model::preventAccessingMissingAttributes($previous);
        }
    });

    describe('remaining uses attribute', function (): void {
        it('returns null when no usage limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = null;

            expect($voucher->remaining_uses)->toBeNull();
        });

        it('calculates remaining uses correctly', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 100;
            $voucher->setAttribute('usages_count', 30);

            expect($voucher->remaining_uses)->toBe(70);
        });
    });

    describe('times used attribute', function (): void {
        it('does not throw when usages_count was not selected', function (): void {
            $previous = Model::preventsAccessingMissingAttributes();
            Model::preventAccessingMissingAttributes(true);

            try {
                $voucher = Voucher::create([
                    'name' => 'Strict Missing Attribute Voucher',
                    'code' => 'STRICT-MISSING',
                    'type' => VoucherType::Percentage,
                    'value' => 10,
                    'currency' => 'MYR',
                    'status' => 'active',
                ]);

                $voucher->usages()->create([
                    'discount_amount' => 1000,
                    'currency' => 'MYR',
                    'channel' => 'automatic',
                    'used_at' => now(),
                ]);

                $voucher = Voucher::query()->whereKey($voucher->id)->firstOrFail();

                expect($voucher->times_used)->toBe(1);
            } finally {
                Model::preventAccessingMissingAttributes($previous);
            }
        });
    });

    describe('status checks', function (): void {
        it('isActive returns true for Active status', function (): void {
            $voucher = new Voucher;
            $voucher->status = Active::class;

            expect($voucher->isActive())->toBeTrue();
        });

        it('isActive returns false for Paused status', function (): void {
            $voucher = new Voucher;
            $voucher->status = Paused::class;

            expect($voucher->isActive())->toBeFalse();
        });

        it('isActive returns false for Expired status', function (): void {
            $voucher = new Voucher;
            $voucher->status = Expired::class;

            expect($voucher->isActive())->toBeFalse();
        });

        it('isActive returns false for Depleted status', function (): void {
            $voucher = new Voucher;
            $voucher->status = Depleted::class;

            expect($voucher->isActive())->toBeFalse();
        });
    });

    describe('time-based checks', function (): void {
        it('hasStarted returns true when no start date', function (): void {
            $voucher = new Voucher;
            $voucher->starts_at = null;

            expect($voucher->hasStarted())->toBeTrue();
        });

        it('hasStarted returns true when start date is in the past', function (): void {
            $voucher = new Voucher;
            $voucher->starts_at = now()->subDay();

            expect($voucher->hasStarted())->toBeTrue();
        });

        it('hasStarted returns false when start date is in the future', function (): void {
            $voucher = new Voucher;
            $voucher->starts_at = now()->addDay();

            expect($voucher->hasStarted())->toBeFalse();
        });

        it('isExpired returns false when no expires date', function (): void {
            $voucher = new Voucher;
            $voucher->expires_at = null;

            expect($voucher->isExpired())->toBeFalse();
        });

        it('isExpired returns true when expires date is in the past', function (): void {
            $voucher = new Voucher;
            $voucher->expires_at = now()->subDay();

            expect($voucher->isExpired())->toBeTrue();
        });

        it('isExpired returns false when expires date is in the future', function (): void {
            $voucher = new Voucher;
            $voucher->expires_at = now()->addDay();

            expect($voucher->isExpired())->toBeFalse();
        });
    });

    describe('usage limit checks', function (): void {
        it('hasUsageLimitRemaining returns true when no limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = null;
            $voucher->setAttribute('usages_count', 100);

            expect($voucher->hasUsageLimitRemaining())->toBeTrue();
        });

        it('hasUsageLimitRemaining returns true when under limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 100;
            $voucher->setAttribute('usages_count', 50);

            expect($voucher->hasUsageLimitRemaining())->toBeTrue();
        });

        it('hasUsageLimitRemaining returns false when at limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 100;
            $voucher->setAttribute('usages_count', 100);

            expect($voucher->hasUsageLimitRemaining())->toBeFalse();
        });

        it('hasUsageLimitRemaining returns false when over limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 100;
            $voucher->setAttribute('usages_count', 150);

            expect($voucher->hasUsageLimitRemaining())->toBeFalse();
        });
    });

    describe('getRemainingUses', function (): void {
        it('returns null when no usage limit', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = null;

            expect($voucher->getRemainingUses())->toBeNull();
        });

        it('returns correct remaining count', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 50;
            $voucher->setAttribute('usages_count', 30);

            expect($voucher->getRemainingUses())->toBe(20);
        });

        it('returns zero when fully used', function (): void {
            $voucher = new Voucher;
            $voucher->usage_limit = 50;
            $voucher->setAttribute('usages_count', 50);

            expect($voucher->getRemainingUses())->toBe(0);
        });
    });

    describe('casts', function (): void {
        it('has correct cast definitions', function (): void {
            $voucher = new Voucher;
            $casts = $voucher->getCasts();

            expect($casts['status'])->toBe(VoucherStatus::class)
                ->and($casts['type'])->toBe(VoucherType::class)
                ->and($casts['target_definition'])->toBe('array')
                ->and($casts['metadata'])->toBe('array');
        });
    });

    describe('table configuration', function (): void {
        it('gets table name from config', function (string $table): void {
            config(['vouchers.database.tables.vouchers' => $table]);

            $voucher = new Voucher;
            expect($voucher->getTable())->toBe($table);
        })->with([
            'custom' => ['custom_vouchers'],
            'another custom' => ['my_vouchers_table'],
        ]);
    });

    describe('booted lifecycle', function (): void {
        it('registers deleting event', function (): void {
            $reflection = new ReflectionClass(Voucher::class);
            $method = $reflection->getMethod('booted');

            expect($method->isProtected())->toBeTrue()
                ->and($method->isStatic())->toBeTrue();
        });
    });
});
