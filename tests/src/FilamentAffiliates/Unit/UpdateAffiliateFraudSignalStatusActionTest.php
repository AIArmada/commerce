<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\States\Active;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Actions\UpdateAffiliateFraudSignalStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);

    AffiliateFraudSignal::query()->delete();
    Affiliate::query()->delete();
});

it('updates a fraud signal status with reviewed metadata inside the current owner scope', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Owner',
        'email' => 'fraud-action-owner@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $owner->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($owner);

    $signal = OwnerContext::withOwner($owner, function (): AffiliateFraudSignal {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Scoped Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        return AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'velocity',
            'risk_points' => 80,
            'severity' => FraudSeverity::Critical,
            'description' => 'Velocity abuse detected',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);
    });

    OwnerContext::withOwner($owner, function () use ($signal, $owner): void {
        UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Dismissed);

        $signal->refresh();

        expect($signal->status)->toBe(FraudSignalStatus::Dismissed)
            ->and($signal->reviewed_by)->toBe((string) $owner->getAuthIdentifier())
            ->and($signal->reviewed_at)->not->toBeNull();
    });
});

it('blocks cross-tenant fraud signal status updates', function (): void {
    $ownerA = User::create([
        'name' => 'Fraud Action Owner A',
        'email' => 'fraud-action-owner-a@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerA, function () use ($ownerA): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $ownerA->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($ownerA);

    $ownerB = User::create([
        'name' => 'Fraud Action Owner B',
        'email' => 'fraud-action-owner-b@example.com',
        'password' => 'secret',
    ]);

    $signal = OwnerContext::withOwner($ownerB, function (): AffiliateFraudSignal {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Other Tenant Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        return AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'pattern',
            'risk_points' => 65,
            'severity' => FraudSeverity::High,
            'description' => 'Pattern mismatch detected',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);
    });

    OwnerContext::withOwner($ownerA, function () use ($signal): void {
        expect(fn () => UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Confirmed))
            ->toThrow(ModelNotFoundException::class);
    });
});

it('blocks fraud signal status updates when user lacks fraud update permission', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Unauthorized Owner',
        'email' => 'fraud-action-unauthorized-owner@example.com',
        'password' => 'secret',
    ]);

    $this->actingAs($owner);

    $signal = OwnerContext::withOwner($owner, function (): AffiliateFraudSignal {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Unauthorized Scoped Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        return AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'self_referral',
            'risk_points' => 70,
            'severity' => FraudSeverity::High,
            'description' => 'Unauthorized action check',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);
    });

    OwnerContext::withOwner($owner, function () use ($signal): void {
        expect(fn () => UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Dismissed))
            ->toThrow(AuthorizationException::class);
    });

    $signal->refresh();

    expect($signal->status)->toBe(FraudSignalStatus::Detected)
        ->and($signal->reviewed_by)->toBeNull()
        ->and($signal->reviewed_at)->toBeNull();
});

it('allows fraud signal status updates when user has the canonical fraud update permission', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Approver',
        'email' => 'fraud-action-approver@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $owner->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($owner);

    $signal = OwnerContext::withOwner($owner, function (): AffiliateFraudSignal {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Approve Scoped Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        return AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'velocity',
            'risk_points' => 75,
            'severity' => FraudSeverity::High,
            'description' => 'Approve permission coverage',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);
    });

    OwnerContext::withOwner($owner, function () use ($signal, $owner): void {
        UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Dismissed);

        $signal->refresh();

        expect($signal->status)->toBe(FraudSignalStatus::Dismissed)
            ->and($signal->reviewed_by)->toBe((string) $owner->getAuthIdentifier())
            ->and($signal->reviewed_at)->not->toBeNull();
    });
});

it('confirms fraud signal with review notes when requested', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Reviewer',
        'email' => 'fraud-action-reviewer@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $owner->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($owner);

    $signal = OwnerContext::withOwner($owner, function (): AffiliateFraudSignal {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Scoped Affiliate With Conversion',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        $signal = AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'rule_code' => 'pattern',
            'risk_points' => 90,
            'severity' => FraudSeverity::Critical,
            'description' => 'Pattern anomaly',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);

        return $signal;
    });

    OwnerContext::withOwner($owner, function () use ($signal): void {
        UpdateAffiliateFraudSignalStatus::run(
            $signal,
            FraudSignalStatus::Confirmed,
            'Confirmed by risk analyst',
            true,
        );
    });

    $signal->refresh();

    expect($signal->status)->toBe(FraudSignalStatus::Confirmed)
        ->and($signal->evidence)->toBeArray()
        ->and($signal->evidence['review_notes'])->toBe('Confirmed by risk analyst');
});

it('rejecting the linked conversion voids its holding', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Voider',
        'email' => 'fraud-action-voider@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $owner->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($owner);

    [$signal, $conversion, $affiliate] = OwnerContext::withOwner($owner, function (): array {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Void Scoped Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        $conversion = AffiliateConversion::create([
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'subtotal_minor' => 50000,
            'value_minor' => 50000,
            'commission_minor' => 5000,
            'commission_currency' => 'USD',
            'status' => PendingConversion::class,
            'occurred_at' => now()->subDay(),
        ]);

        app(ApplyConversionAccounting::class)->handle($conversion);

        $signal = AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'conversion_id' => $conversion->getKey(),
            'rule_code' => 'pattern',
            'risk_points' => 90,
            'severity' => FraudSeverity::Critical,
            'description' => 'Pattern anomaly',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);

        return [$signal, $conversion, $affiliate];
    });

    OwnerContext::withOwner($owner, function () use ($signal, $conversion, $affiliate): void {
        UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Confirmed, null, true);

        expect($signal->fresh()->status)->toBe(FraudSignalStatus::Confirmed)
            ->and($conversion->fresh()->status->equals(RejectedConversion::class))->toBeTrue();

        $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

        expect($balance->holding_minor)->toBe(0)
            ->and($balance->available_minor)->toBe(0)
            ->and($balance->lifetime_earnings_minor)->toBe(0);
    });
});

it('keeps the review when the linked conversion is reserved by an open payout', function (): void {
    $owner = User::create([
        'name' => 'Fraud Action Reserved',
        'email' => 'fraud-action-reserved@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        Permission::firstOrCreate(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
        $owner->givePermissionTo('affiliate-fraud-signal.update');
    });

    $this->actingAs($owner);

    [$signal, $conversion, $payoutId] = OwnerContext::withOwner($owner, function (): array {
        $affiliate = Affiliate::create([
            'code' => 'AFF-' . Str::uuid(),
            'name' => 'Reserved Scoped Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);

        $conversion = AffiliateConversion::create([
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'subtotal_minor' => 50000,
            'value_minor' => 50000,
            'commission_minor' => 5000,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => now()->subDay(),
        ]);

        app(ApplyConversionAccounting::class)->handle($conversion);

        $signal = AffiliateFraudSignal::create([
            'affiliate_id' => $affiliate->getKey(),
            'conversion_id' => $conversion->getKey(),
            'rule_code' => 'pattern',
            'risk_points' => 90,
            'severity' => FraudSeverity::Critical,
            'description' => 'Pattern anomaly',
            'status' => FraudSignalStatus::Detected,
            'detected_at' => now(),
        ]);

        $payout = app(CreatePayout::class)->handle([$conversion->getKey()]);

        return [$signal, $conversion, (string) $payout->getKey()];
    });

    OwnerContext::withOwner($owner, function () use ($signal, $conversion, $payoutId): void {
        UpdateAffiliateFraudSignalStatus::run($signal, FraudSignalStatus::Confirmed, 'Analyst notes kept', true);

        expect($signal->fresh()->status)->toBe(FraudSignalStatus::Confirmed)
            ->and($signal->fresh()->evidence['review_notes'])->toBe('Analyst notes kept')
            ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();

        $notifications = collect(sent_filament_notifications());
        $bodies = $notifications->pluck('body')->filter()->all();

        expect($notifications->pluck('title')->all())->toContain('Review saved; linked conversion kept')
            ->and($bodies)->not->toBeEmpty();

        foreach ($bodies as $body) {
            if (str_contains((string) $body, $payoutId)) {
                return;
            }
        }

        $this->fail('No notification body points at the blocking payout.');
    });
});
