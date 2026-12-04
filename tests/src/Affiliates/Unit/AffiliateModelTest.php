<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Events\AffiliateActivated;
use AIArmada\Affiliates\Events\AffiliateCreated;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAccountingReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodReader;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutHold;
use AIArmada\Affiliates\Features\Upline\Api\RankAdministration;
use AIArmada\Affiliates\Features\Upline\Api\RankDirectory;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\AffiliateStatus;
use AIArmada\Affiliates\States\Disabled;
use AIArmada\Affiliates\States\Draft;
use AIArmada\Affiliates\States\Paused;
use AIArmada\Affiliates\States\Pending;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

describe('Affiliate Model - Owner Scopes', function (): void {
    test('scopeForOwner filters by owner when enabled', function (): void {
        config(['affiliates.owner.enabled' => true]);

        $owner1 = new class extends Model
        {
            public function getMorphClass()
            {
                return 'User';
            }

            public function getKey()
            {
                return 1;
            }
        };

        $affiliate1 = OwnerContext::withOwner($owner1, function (): Affiliate {
            $model = new Affiliate([
                'code' => 'AFF1',
                'name' => 'Test Affiliate 1',
                'status' => Active::class,
                'commission_type' => 'percentage',
                'commission_rate' => 500,
                'currency' => 'USD',
            ]);
            $model->forceFill([
                'owner_type' => 'User',
                'owner_id' => 1,
            ]);
            $model->save();

            return $model;
        });

        $owner2 = new class extends Model
        {
            public function getMorphClass()
            {
                return 'User';
            }

            public function getKey()
            {
                return 2;
            }
        };

        $affiliate2 = OwnerContext::withOwner($owner2, function (): Affiliate {
            $model = new Affiliate([
                'code' => 'AFF2',
                'name' => 'Test Affiliate 2',
                'status' => Active::class,
                'commission_type' => 'percentage',
                'commission_rate' => 500,
                'currency' => 'USD',
            ]);
            $model->forceFill([
                'owner_type' => 'User',
                'owner_id' => 2,
            ]);
            $model->save();

            return $model;
        });

        $results = Affiliate::forOwner($owner1)->pluck('id');

        expect($results)->toContain($affiliate1->id);
        expect($results)->not->toContain($affiliate2->id);
    });

    test('scopeForOwner returns all when disabled', function (): void {
        config(['affiliates.owner.enabled' => false]);

        $affiliate1 = Affiliate::create([
            'code' => 'AFF1',
            'name' => 'Test Affiliate 1',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        $affiliate2 = Affiliate::create([
            'code' => 'AFF2',
            'name' => 'Test Affiliate 2',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        $results = Affiliate::forOwner()->pluck('id');

        expect($results)->toContain($affiliate1->id);
        expect($results)->toContain($affiliate2->id);
    });
});

describe('Affiliate Directory - Unambiguous Lookup', function (): void {
    test('rejects empty and ambiguous default voucher codes', function (): void {
        config(['affiliates.owner.enabled' => false]);

        $first = Affiliate::create([
            'code' => 'LOOKUP-ONE',
            'name' => 'Lookup One',
            'status' => Active::class,
            'default_voucher_code' => 'shared-code',
        ]);

        $directory = app(AffiliateDirectory::class);

        expect($directory->findByDefaultVoucherCode(' SHARED-CODE ')?->id)->toBe($first->id)
            ->and($directory->findByCode(' '))->toBeNull()
            ->and($directory->findByDefaultVoucherCode(' '))->toBeNull();

        Affiliate::create([
            'code' => 'LOOKUP-TWO',
            'name' => 'Lookup Two',
            'status' => Active::class,
            'default_voucher_code' => 'SHARED-CODE',
        ]);

        expect($directory->findByDefaultVoucherCode('shared-code'))->toBeNull();
    });
});

describe('Affiliate Model - Status Methods', function (): void {
    test('isActive returns true for active status', function (): void {
        $affiliate = new Affiliate(['status' => new Active(new Affiliate)]);
        expect($affiliate->isActive())->toBeTrue();
    });

    test('isActive returns false for non-active status', function (): void {
        $affiliate = new Affiliate(['status' => new Pending(new Affiliate)]);
        expect($affiliate->isActive())->toBeFalse();
    });

    test('isActive returns false for paused status', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAUSED-001',
            'name' => 'Paused Affiliate',
            'status' => Paused::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect($affiliate->isActive())->toBeFalse();
        expect($affiliate->status->equals(Paused::class))->toBeTrue();
    });

    test('isActive returns false for disabled status', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'DISABLED-001',
            'name' => 'Disabled Affiliate',
            'status' => Disabled::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect($affiliate->isActive())->toBeFalse();
        expect($affiliate->status->equals(Disabled::class))->toBeTrue();
    });
});

describe('Affiliate Model - Relationships', function (): void {
    test('reads attribution counts from the owning feature', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'AFF1',
            'name' => 'Test Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);
        expect(app(AttributionReportingReader::class)->count((string) $affiliate->getKey()))->toBe(0);
    });

    test('reads conversion counts through the owning feature', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'AFF1',
            'name' => 'Test Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);
        expect(app(ConversionStatisticsReader::class)->count([(string) $affiliate->getKey()], spl_object_id($affiliate->getConnection())))->toBe(0);
    });

    test('has parent relationship', function (): void {
        $affiliate = new Affiliate;
        expect($affiliate->parent())->toBeInstanceOf(BelongsTo::class);
    });

    test('has children relationship', function (): void {
        $affiliate = new Affiliate;
        expect($affiliate->children())->toBeInstanceOf(HasMany::class);
    });

    test('checks tracking link records through Attribution', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'LINK-001',
            'name' => 'Link Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        $reader = app(TrackingLinkReader::class);
        expect($reader->hasRecords((string) $affiliate->getKey()))->toBeFalse();
        $link = AffiliateLink::query()->create([
            'affiliate_id' => $affiliate->getKey(),
            'destination_url' => 'https://example.com',
            'tracking_url' => 'https://example.com/go/test',
        ]);
        expect($reader->hasRecords((string) $affiliate->getKey()))->toBeTrue()
            ->and($reader->belongsTo((string) $link->getKey(), (string) $affiliate->getKey()))->toBeTrue()
            ->and($reader->belongsTo('invalid-id', (string) $affiliate->getKey()))->toBeFalse();
    });

    test('reads payout history through the owning feature', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAY-001',
            'name' => 'Payout Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect(app(PayoutAccountingReader::class)->hasAffiliateHistory($affiliate->id, spl_object_id($affiliate->getConnection())))->toBeFalse();
    });

    test('deleting an affiliate clears fraud signals through the owning feature', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'FRAUD-001',
            'name' => 'Fraud Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        $signal = AffiliateFraudSignal::query()->create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'TEST',
            'risk_points' => 10,
            'severity' => FraudSeverity::Low,
            'description' => 'Fraud signal cleanup',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);

        app(AffiliateRemoval::class)->delete((string) $affiliate->getKey());

        expect(AffiliateFraudSignal::query()->whereKey($signal->getKey())->exists())->toBeFalse();
    });

    test('reads balance records through the conversions feature', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'BAL-001',
            'name' => 'Balance Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect(app(BalanceReader::class)->forAffiliate((string) $affiliate->getKey()))->toBe([]);
    });

    test('has many payout methods', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PM-001',
            'name' => 'Payout Method Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect(app(PayoutMethodReader::class)->hasRecords($affiliate->id))->toBeFalse();
    });

    test('has many payout holds', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'HOLD-001',
            'name' => 'Hold Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        expect(app(PayoutHoldReader::class)->count($affiliate->id))->toBe(0);
    });

    test('resolves assigned rank through the Upline directory', function (): void {
        $rankId = app(RankAdministration::class)->create([
            'name' => 'Directory Rank',
            'slug' => 'directory-rank',
            'level' => 1,
            'commission_rate_basis_points' => 1000,
        ]);
        $affiliate = new Affiliate(['rank_id' => $rankId]);

        expect(app(RankDirectory::class)->label($affiliate->rank_id))->toBe('Directory Rank');
    });

    test('parent-child relationship works correctly', function (): void {
        $parent = Affiliate::create([
            'code' => 'PARENT-001',
            'name' => 'Parent Affiliate',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        $child = Affiliate::create([
            'code' => 'CHILD-001',
            'name' => 'Child Affiliate',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
            'parent_affiliate_id' => $parent->id,
        ]);

        expect($child->parent->id)->toBe($parent->id);
        expect($parent->children)->toHaveCount(1);
        expect($parent->children->first()->id)->toBe($child->id);
    });
});

describe('Affiliate Model - Payout Hold Methods', function (): void {
    test('hasActivePayoutHold returns true with unreleased hold', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'HOLDCHECK-001',
            'name' => 'Hold Check Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliatePayoutHold::create([
            'affiliate_id' => $affiliate->id,
            'reason' => 'Under review',
            'released_at' => null,
        ]);

        expect(app(PayoutHoldReader::class)->hasActive($affiliate->id))->toBeTrue();
    });

    test('hasActivePayoutHold returns false when hold is released', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'RELEASE-001',
            'name' => 'Release Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliatePayoutHold::create([
            'affiliate_id' => $affiliate->id,
            'reason' => 'Was under review',
            'released_at' => now(),
        ]);

        expect(app(PayoutHoldReader::class)->hasActive($affiliate->id))->toBeFalse();
    });

    test('hasActivePayoutHold returns false when hold is expired', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'EXPIRE-001',
            'name' => 'Expire Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliatePayoutHold::create([
            'affiliate_id' => $affiliate->id,
            'reason' => 'Temporary hold',
            'expires_at' => now()->subDay(),
        ]);

        expect(app(PayoutHoldReader::class)->hasActive($affiliate->id))->toBeFalse();
    });

    test('hasActivePayoutHold returns false with no holds', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'NOHOLD-001',
            'name' => 'No Hold Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        expect(app(PayoutHoldReader::class)->hasActive($affiliate->id))->toBeFalse();
    });
});

describe('Affiliate Model - Payout Request Methods', function (): void {
    test('canRequestPayout returns false when not active', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAYOUT-INACTIVE',
            'name' => 'Payout Inactive Test',
            'status' => Paused::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        expect($affiliate->canRequestPayout())->toBeFalse();
    });

    test('inconsistent lifecycle timestamps fail closed for payout eligibility', function (): void {
        $affiliate = new Affiliate(['status' => Active::class, 'paused_at' => now()]);

        expect($affiliate->canReceivePayout())->toBeFalse()
            ->and($affiliate->canRequestPayout())->toBeFalse();

        $affiliate->paused_at = null;
        $affiliate->deactivated_at = now();

        expect($affiliate->canReceivePayout())->toBeFalse()
            ->and($affiliate->canRequestPayout())->toBeFalse();
    });

    test('does not expose an optional voucher ORM relationship', function (): void {
        expect(method_exists(Affiliate::class, 'vouchers'))->toBeFalse();
    });

    test('canRequestPayout returns false with active hold', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAYOUT-HOLD',
            'name' => 'Payout Hold Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliatePayoutHold::create([
            'affiliate_id' => $affiliate->id,
            'reason' => 'Hold active',
        ]);

        expect($affiliate->canRequestPayout())->toBeFalse();
    });

    test('canRequestPayout returns false without balance', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAYOUT-NOBAL',
            'name' => 'Payout No Balance Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        expect($affiliate->canRequestPayout())->toBeFalse();
    });

    test('canRequestPayout returns false with zero available balance', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAYOUT-ZEROBAL',
            'name' => 'Zero Balance Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliateBalance::create([
            'affiliate_id' => $affiliate->id,
            'available_minor' => 0,
            'holding_minor' => 0,
            'lifetime_earnings_minor' => 0,
            'minimum_payout_minor' => 1000,
            'currency' => 'USD',
        ]);

        expect($affiliate->canRequestPayout())->toBeFalse();
    });

    test('canRequestPayout returns true when all conditions met', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PAYOUT-OK',
            'name' => 'Payout OK Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliateBalance::create([
            'affiliate_id' => $affiliate->id,
            'available_minor' => 10000,
            'holding_minor' => 0,
            'lifetime_earnings_minor' => 10000,
            'minimum_payout_minor' => 1000,
            'currency' => 'USD',
        ]);

        expect($affiliate->canRequestPayout())->toBeTrue();
    });
});

describe('Affiliate Model - Accessors', function (): void {
    test('email accessor returns contact_email', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'EMAIL-001',
            'name' => 'Email Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
            'contact_email' => 'test@example.com',
        ]);

        expect($affiliate->email)->toBe('test@example.com');
    });

    test('invalid contact replacement preserves the existing email', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'EMAIL-ROLLBACK',
            'name' => 'Contact Rollback',
            'status' => Active::class,
            'contact_email' => 'original@example.com',
            'website_url' => 'https://example.com',
        ]);

        expect(fn () => $affiliate->update(['contact_email' => 'not-an-email']))
            ->toThrow(ValidationException::class)
            ->and($affiliate->fresh()->contact_email)->toBe('original@example.com')
            ->and($affiliate->fresh()->website_url)->toBe('https://example.com');
    });

    test('stores commission rate in basis points', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'RATE-001',
            'name' => 'Rate Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1500,
            'currency' => 'USD',
        ]);

        expect($affiliate->commission_rate)->toBe(1500);
    });
});

describe('Affiliate Model - Casts', function (): void {
    test('persists required fields and casts affiliate status', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'CAST-001',
            'name' => 'Cast Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ])->refresh();

        expect($affiliate->code)->toBe('CAST-001')
            ->and($affiliate->name)->toBe('Cast Test')
            ->and($affiliate->status)->toBeInstanceOf(AffiliateStatus::class)
            ->and($affiliate->isActive())->toBeTrue();
    });

    test('casts commission_type as enum', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'TYPE-001',
            'name' => 'Type Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        expect($affiliate->commission_type)->toBeInstanceOf(CommissionType::class);
    });

    test('casts metadata as array', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'META-001',
            'name' => 'Metadata Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
            'metadata' => ['key' => 'value'],
        ]);

        expect($affiliate->metadata)->toBeArray()
            ->and($affiliate->metadata['key'])->toBe('value');
    });

    test('casts activated_at as datetime', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'ACTIVATED-001',
            'name' => 'Activated Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
            'activated_at' => now(),
        ]);

        expect($affiliate->activated_at)->toBeInstanceOf(CarbonInterface::class);
    });
});

describe('Affiliate Model - Events', function (): void {
    test('dispatches AffiliateCreated event on creation', function (): void {
        Event::fake([AffiliateCreated::class]);

        $affiliate = Affiliate::create([
            'code' => 'EVENT-001',
            'name' => 'Event Test Affiliate',
            'status' => Draft::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        Event::assertDispatched(AffiliateCreated::class, fn (AffiliateCreated $event): bool => $event->affiliate->id === $affiliate->id);
    });

    test('dispatches AffiliateActivated event when status changes to Active', function (): void {
        Event::fake([AffiliateActivated::class, AffiliateCreated::class]);

        $affiliate = Affiliate::create([
            'code' => 'ACTIVATE-001',
            'name' => 'Activation Test',
            'status' => Draft::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        $affiliate->update(['status' => Active::class]);

        Event::assertDispatched(AffiliateActivated::class, fn (AffiliateActivated $event): bool => $event->affiliate->id === $affiliate->id);
    });

    test('does not dispatch AffiliateActivated when status stays same', function (): void {
        Event::fake([AffiliateActivated::class, AffiliateCreated::class]);

        $affiliate = Affiliate::create([
            'code' => 'SAME-001',
            'name' => 'Same Status Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        Event::assertNotDispatched(AffiliateActivated::class);

        $affiliate->update(['name' => 'Updated Name']);

        Event::assertNotDispatched(AffiliateActivated::class);
    });
});

describe('Affiliate Model - Cascade Deletes', function (): void {
    test('cascade deletes attributions on delete', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'CASCADE-001',
            'name' => 'Cascade Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliateAttribution::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'cart_instance' => 'default',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test Browser',
        ]);

        app(AffiliateRemoval::class)->delete((string) $affiliate->getKey());

        expect(AffiliateAttribution::where('affiliate_id', $affiliate->id)->count())->toBe(0);
    });

    test('rejects deletion when the affiliate has conversion history', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'CASCADE-002',
            'name' => 'Cascade Conversion Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'external_reference' => 'ORDER-CASCADE',
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'commission_currency' => 'USD',
            'status' => PendingConversion::class,
        ]);

        expect(fn () => app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))
            ->toThrow(ValidationException::class)
            ->and($affiliate->fresh())->not->toBeNull()
            ->and(AffiliateConversion::where('affiliate_id', $affiliate->id)->count())->toBe(1);
    });

    test('nulls parent_affiliate_id of children on delete', function (): void {
        $parent = Affiliate::create([
            'code' => 'PARENT-CASCADE',
            'name' => 'Parent Cascade',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        $child = Affiliate::create([
            'code' => 'CHILD-CASCADE',
            'name' => 'Child Cascade',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
            'parent_affiliate_id' => $parent->id,
        ]);

        app(AffiliateRemoval::class)->delete((string) $parent->getKey());
        $child->refresh();

        expect($child->parent_affiliate_id)->toBeNull();
    });
});

describe('Affiliate Model - Table Configuration', function (): void {
    test('uses correct table name from config', function (): void {
        $affiliate = new Affiliate;
        expect($affiliate->getTable())->toBe('affiliate_affiliates');
    });
});

test('identity write guard rejects foreign owners and mismatched connections', function (): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => true]);
    $ownerA = User::create(['name' => 'Guard Owner A', 'email' => 'guard-owner-a@example.com', 'password' => 'secret']);
    $ownerB = User::create(['name' => 'Guard Owner B', 'email' => 'guard-owner-b@example.com', 'password' => 'secret']);
    $affiliate = OwnerContext::withOwner($ownerA, fn (): Affiliate => Affiliate::create([
        'code' => 'IDENTITY-GUARD',
        'name' => 'Identity Guard Affiliate',
        'status' => Active::class,
    ]));

    $guard = app(AffiliateAccessGuard::class);
    $connection = $affiliate->getConnection();
    $identity = spl_object_id($connection);

    OwnerContext::withOwner($ownerA, function () use ($guard, $affiliate, $connection, $identity): void {
        $guard->assertCanWrite($affiliate->id, $identity);
        $connection->transaction(fn () => $guard->lockForWrite($affiliate->id, $identity));
        expect(fn () => $guard->assertCanWrite($affiliate->id, -1))->toThrow(LogicException::class)
            ->and(fn () => $guard->assertCanWrite('not-a-uuid', $identity))->toThrow(ModelNotFoundException::class);
    });

    OwnerContext::withOwner($ownerB, function () use ($guard, $affiliate, $connection, $identity): void {
        expect(fn () => $connection->transaction(fn () => $guard->lockForWrite($affiliate->id, $identity)))
            ->toThrow(AuthorizationException::class);
    });

    $global = OwnerContext::withOwner(null, fn (): Affiliate => Affiliate::create([
        'code' => 'IDENTITY-GUARD-GLOBAL',
        'name' => 'Global Identity Guard Affiliate',
        'status' => Active::class,
    ]));

    OwnerContext::withOwner($ownerA, function () use ($guard, $global, $connection, $identity): void {
        expect(Affiliate::query()->forOwner(includeGlobal: true)->whereKey($global->id)->exists())->toBeTrue()
            ->and(fn () => $guard->assertCanWrite($global->id, $identity))->toThrow(AuthorizationException::class)
            ->and(fn () => $connection->transaction(fn () => $guard->lockForWrite($global->id, $identity)))->toThrow(AuthorizationException::class);
    });

    OwnerContext::withOwner(null, function () use ($guard, $global, $connection, $identity): void {
        $guard->assertCanWrite($global->id, $identity);
        $connection->transaction(fn () => $guard->lockForWrite($global->id, $identity));
    });
});

test('affiliate-derived owner scope protects retained records against cross-tenant writes', function (): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => true]);
    $ownerA = User::create(['name' => 'Derived Owner A', 'email' => 'derived-owner-a@example.com', 'password' => 'secret']);
    $ownerB = User::create(['name' => 'Derived Owner B', 'email' => 'derived-owner-b@example.com', 'password' => 'secret']);

    [$first, $hold] = OwnerContext::withOwner($ownerA, function (): array {
        $affiliate = Affiliate::create(['code' => 'DERIVED-A', 'name' => 'Derived A', 'status' => Active::class]);

        return [$affiliate, AffiliatePayoutHold::create(['affiliate_id' => $affiliate->id, 'reason' => 'Owner A hold'])];
    });
    $second = OwnerContext::withOwner($ownerB, fn (): Affiliate => Affiliate::create([
        'code' => 'DERIVED-B', 'name' => 'Derived B', 'status' => Active::class,
    ]));

    OwnerContext::withOwner($ownerB, function () use ($hold, $second): void {
        expect(AffiliatePayoutHold::query()->find($hold->id))->toBeNull()
            ->and(fn () => $hold->delete())->toThrow(AuthorizationException::class)
            ->and(fn () => $hold->update(['affiliate_id' => $second->id]))->toThrow(AuthorizationException::class);
    });

    OwnerContext::withOwner($ownerA, function () use ($hold, $first): void {
        $saved = AffiliatePayoutHold::query()->findOrFail($hold->id);
        expect($saved->affiliate_id)->toBe($first->id)
            ->and($saved->reason)->toBe('Owner A hold');
    });
});

test('enforces global case-insensitive affiliate code uniqueness across owner scopes', function (): void {
    config(['affiliates.owner.enabled' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => Affiliate::create([
        'code' => 'Case-Sensitive-Code',
        'name' => 'Case Code Owner',
        'status' => Active::class,
    ]));

    $directory = app(AffiliateDirectory::class);

    OwnerContext::withOwner($owner, function () use ($affiliate, $directory): void {
        expect($directory->findByCode(' CASE-SENSITIVE-CODE ')?->id)->toBe($affiliate->id)
            ->and($directory->codeAvailable('case-sensitive-code', $affiliate->id))->toBeTrue();
    });

    OwnerContext::withOwner($other, function () use ($affiliate, $directory): void {
        expect($directory->findByCode('case-sensitive-code'))->toBeNull()
            ->and($directory->codeAvailable('case-sensitive-code'))->toBeFalse()
            ->and($directory->codeAvailable('bad code'))->toBeFalse()
            ->and($directory->codeAvailable('Unused-Code'))->toBeTrue();

        expect(fn () => $affiliate->getConnection()->transaction(fn () => Affiliate::create([
            'code' => 'case-sensitive-code',
            'name' => 'Different Code Owner',
            'status' => Active::class,
        ])))->toThrow(QueryException::class);
    });
});

it('honors an aliased table for self-join queries', function (): void {
    $affiliate = new Affiliate;
    $default = $affiliate->getTable();

    $affiliate->setTable('affiliate_alias');

    expect($affiliate->getTable())->toBe('affiliate_alias')
        ->and($default)->toBe(config('affiliates.database.tables.affiliates', 'affiliates'));
});
