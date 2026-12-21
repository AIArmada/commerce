<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Pages\FraudReviewPage;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

beforeEach(function (): void {
    AffiliateFraudSignal::query()->delete();
    AffiliateConversion::query()->delete();
    Affiliate::query()->delete();
});

it('executes approve and reject record actions', function (): void {
    $user = User::create([
        'name' => 'Fraud Reviewer',
        'email' => 'fraud-reviewer-actions@example.com',
        'password' => 'secret',
    ]);

    Permission::create(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);

    $user->givePermissionTo('affiliate-fraud-signal.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Fraud Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 500,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now(),
    ]);

    $signalToApprove = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'conversion_id' => $conversion->getKey(),
        'rule_code' => 'velocity',
        'risk_points' => 80,
        'severity' => FraudSeverity::Critical,
        'description' => 'Velocity abuse detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $signalToReject = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'conversion_id' => $conversion->getKey(),
        'rule_code' => 'pattern',
        'risk_points' => 40,
        'severity' => FraudSeverity::Medium,
        'description' => 'Suspicious pattern detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $page = new FraudReviewPage;
    $table = $page->table(Table::make($page));

    $approve = $table->getAction('approve');
    expect($approve)->not->toBeNull();
    $approve?->call(['record' => $signalToApprove]);

    $signalToApprove->refresh();
    expect($signalToApprove->status)->toBe(FraudSignalStatus::Dismissed)
        ->and($signalToApprove->reviewed_by)->toBe((string) $user->getAuthIdentifier())
        ->and($signalToApprove->reviewed_at)->not->toBeNull();

    $reject = $table->getAction('reject');
    expect($reject)->not->toBeNull();
    $reject?->call([
        'record' => $signalToReject,
        'data' => ['notes' => 'Confirmed fraud by QA'],
    ]);

    $signalToReject->refresh();
    $conversion->refresh();

    expect($signalToReject->status)->toBe(FraudSignalStatus::Confirmed)
        ->and($signalToReject->evidence)->toBeArray()
        ->and($signalToReject->evidence['review_notes'])->toBe('Confirmed fraud by QA')
        ->and($conversion->status->equals(RejectedConversion::class))->toBeTrue();
});

it('executes fraud review actions when user has the canonical fraud update permission', function (): void {
    $user = User::create([
        'name' => 'Fraud Approver Only',
        'email' => 'fraud-approver-only@example.com',
        'password' => 'secret',
    ]);

    Permission::create(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);

    $user->givePermissionTo('affiliate-fraud-signal.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Fraud Approver Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $signal = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'velocity',
        'risk_points' => 80,
        'severity' => FraudSeverity::Critical,
        'description' => 'Approve-only fraud review',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $page = new FraudReviewPage;
    $table = $page->table(Table::make($page));

    $approve = $table->getAction('approve');
    expect($approve)->not->toBeNull();
    $approve?->call(['record' => $signal]);

    $signal->refresh();

    expect($signal->status)->toBe(FraudSignalStatus::Dismissed)
        ->and($signal->reviewed_by)->toBe((string) $user->getAuthIdentifier())
        ->and($signal->reviewed_at)->not->toBeNull();
});

it('executes bulk approve and bulk reject actions', function (): void {
    $user = User::create([
        'name' => 'Fraud Bulk Reviewer',
        'email' => 'fraud-reviewer-bulk-actions@example.com',
        'password' => 'secret',
    ]);

    Permission::create(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);

    $user->givePermissionTo('affiliate-fraud-signal.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Fraud Bulk Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 500,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now(),
    ]);

    $bulkApproveSignalA = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'velocity',
        'risk_points' => 80,
        'severity' => FraudSeverity::High,
        'description' => 'Velocity abuse detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $bulkApproveSignalB = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'pattern',
        'risk_points' => 40,
        'severity' => FraudSeverity::Medium,
        'description' => 'Suspicious pattern detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $bulkRejectSignal = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'conversion_id' => $conversion->getKey(),
        'rule_code' => 'self_referral',
        'risk_points' => 90,
        'severity' => FraudSeverity::Critical,
        'description' => 'Self referral detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $page = new FraudReviewPage;
    $table = $page->table(Table::make($page));

    $bulkApprove = $table->getBulkAction('bulk_approve');
    expect($bulkApprove)->not->toBeNull();
    $bulkApprove?->call(['records' => new Collection([$bulkApproveSignalA, $bulkApproveSignalB])]);

    $bulkApproveSignalA->refresh();
    $bulkApproveSignalB->refresh();

    expect($bulkApproveSignalA->status)->toBe(FraudSignalStatus::Dismissed)
        ->and($bulkApproveSignalB->status)->toBe(FraudSignalStatus::Dismissed);

    $bulkReject = $table->getBulkAction('bulk_reject');
    expect($bulkReject)->not->toBeNull();
    $bulkReject?->call(['records' => new Collection([$bulkRejectSignal])]);

    $bulkRejectSignal->refresh();
    $conversion->refresh();

    expect($bulkRejectSignal->status)->toBe(FraudSignalStatus::Confirmed)
        ->and($conversion->status->equals(RejectedConversion::class))->toBeTrue();
});

it('executes hardened advanced bulk fraud review action', function (): void {
    $user = User::create([
        'name' => 'Fraud Advanced Bulk Reviewer',
        'email' => 'fraud-reviewer-advanced-bulk-actions@example.com',
        'password' => 'secret',
    ]);

    Permission::create(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);

    $user->givePermissionTo('affiliate-fraud-signal.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Fraud Advanced Bulk Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $signalA = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'velocity',
        'risk_points' => 70,
        'severity' => FraudSeverity::High,
        'description' => 'Velocity threshold exceeded',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $signalB = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'pattern',
        'risk_points' => 55,
        'severity' => FraudSeverity::Medium,
        'description' => 'Pattern anomaly detected',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $page = new FraudReviewPage;
    $table = $page->table(Table::make($page));

    $advancedBulkReview = $table->getBulkAction('bulk_fraud_review');
    expect($advancedBulkReview)->not->toBeNull();

    $advancedBulkReview?->call([
        'records' => new Collection([$signalA, $signalB]),
        'data' => [
            'status' => FraudSignalStatus::Reviewed->value,
            'review_notes' => 'Analyst reviewed and accepted.',
        ],
    ]);

    $signalA->refresh();
    $signalB->refresh();

    expect($signalA->status)->toBe(FraudSignalStatus::Reviewed)
        ->and($signalB->status)->toBe(FraudSignalStatus::Reviewed)
        ->and($signalA->reviewed_by)->toBe((string) $user->getAuthIdentifier())
        ->and($signalB->reviewed_by)->toBe((string) $user->getAuthIdentifier())
        ->and($signalA->reviewed_at)->not->toBeNull()
        ->and($signalB->reviewed_at)->not->toBeNull()
        ->and($signalA->evidence)->toBeArray()
        ->and($signalB->evidence)->toBeArray()
        ->and($signalA->evidence['review_notes'])->toBe('Analyst reviewed and accepted.')
        ->and($signalB->evidence['review_notes'])->toBe('Analyst reviewed and accepted.');
});

it('blocks fraud review record action when user lacks fraud update permission', function (): void {
    $user = User::create([
        'name' => 'Fraud Unauthorized Reviewer',
        'email' => 'fraud-unauthorized-reviewer@example.com',
        'password' => 'secret',
    ]);

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Fraud Unauthorized Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $signal = AffiliateFraudSignal::create([
        'affiliate_id' => $affiliate->getKey(),
        'rule_code' => 'velocity',
        'risk_points' => 85,
        'severity' => FraudSeverity::Critical,
        'description' => 'Unauthorized review attempt',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $page = new FraudReviewPage;
    $table = $page->table(Table::make($page));

    $approve = $table->getAction('approve');
    expect($approve)->not->toBeNull();

    expect(fn () => $approve?->call(['record' => $signal]))
        ->toThrow(AuthorizationException::class);

    $signal->refresh();

    expect($signal->status)->toBe(FraudSignalStatus::Detected);
});
