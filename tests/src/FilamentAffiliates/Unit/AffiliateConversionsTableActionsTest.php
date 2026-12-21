<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables\AffiliateConversionsTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Spatie\ModelStates\Exceptions\TransitionNotFound;

beforeEach(function (): void {
    AffiliateConversion::query()->delete();
    Affiliate::query()->delete();
    User::query()->where('email', '!=', 'default-owner@example.com')->delete();
    Permission::query()->delete();
});

it('blocks conversion status updates when user lacks moderation permissions', function (): void {
    $user = User::create([
        'name' => 'No Conversion Moderation Permission',
        'email' => 'no-conversion-moderation@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Conversion Authorization Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-' . Str::uuid(),
        'subject_key' => 'checkout:' . Str::uuid(),
        'status' => PendingConversion::class,
        'occurred_at' => now(),
        'subtotal_minor' => 10000,
        'total_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
    ]);

    expect(fn () => AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class))
        ->toThrow(AuthorizationException::class);
});

it('updates conversion status when user has affiliate-conversion.update permission', function (): void {
    Permission::create(['name' => 'affiliate-conversion.update', 'guard_name' => 'web']);

    $user = User::create([
        'name' => 'Conversion Moderator',
        'email' => 'conversion-moderator@example.com',
        'password' => bcrypt('password'),
    ]);
    $user->givePermissionTo('affiliate-conversion.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Conversion Update Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-' . Str::uuid(),
        'subject_key' => 'checkout:' . Str::uuid(),
        'status' => PendingConversion::class,
        'occurred_at' => now(),
        'subtotal_minor' => 15000,
        'total_minor' => 15000,
        'value_minor' => 15000,
        'commission_minor' => 1500,
        'commission_currency' => 'USD',
    ]);

    $updated = AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class);
    $conversion->refresh();

    expect($updated)->toBeTrue()
        ->and($conversion->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->approved_at)->not->toBeNull();
});

it('updates conversion status for canonical conversion moderators', function (): void {
    Permission::create(['name' => 'affiliate-conversion.update', 'guard_name' => 'web']);

    $user = User::create([
        'name' => 'Affiliate Approver',
        'email' => 'affiliate-approver-conversions@example.com',
        'password' => bcrypt('password'),
    ]);
    $user->givePermissionTo('affiliate-conversion.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Conversion Approver Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-' . Str::uuid(),
        'subject_key' => 'checkout:' . Str::uuid(),
        'status' => PendingConversion::class,
        'occurred_at' => now(),
        'subtotal_minor' => 12000,
        'total_minor' => 12000,
        'value_minor' => 12000,
        'commission_minor' => 1200,
        'commission_currency' => 'USD',
    ]);

    $updated = AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class);
    $conversion->refresh();

    expect($updated)->toBeTrue()
        ->and($conversion->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->approved_at)->not->toBeNull();
});

it('refuses to reset an approved conversion back to pending', function (): void {
    Permission::create(['name' => 'affiliate-conversion.update', 'guard_name' => 'web']);

    $user = User::create([
        'name' => 'Conversion Reset Reviewer',
        'email' => 'conversion-reset-reviewer@example.com',
        'password' => bcrypt('password'),
    ]);
    $user->givePermissionTo('affiliate-conversion.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Conversion Reset Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-' . Str::uuid(),
        'subject_key' => 'checkout:' . Str::uuid(),
        'status' => PendingConversion::class,
        'occurred_at' => now(),
        'subtotal_minor' => 14000,
        'total_minor' => 14000,
        'value_minor' => 14000,
        'commission_minor' => 1400,
        'commission_currency' => 'USD',
    ]);

    AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class);
    $conversion->refresh();

    expect($conversion->approved_at)->not->toBeNull();

    expect(fn (): bool => AffiliateConversionsTable::updateStatus($conversion, PendingConversion::class))
        ->toThrow(TransitionNotFound::class);
    $conversion->refresh();

    expect($conversion->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->approved_at)->not->toBeNull();
});

it('requires approval before a conversion can be marked as paid', function (): void {
    Permission::create(['name' => 'affiliate-conversion.update', 'guard_name' => 'web']);

    $user = User::create([
        'name' => 'Conversion Paid Marker',
        'email' => 'conversion-paid-marker@example.com',
        'password' => bcrypt('password'),
    ]);
    $user->givePermissionTo('affiliate-conversion.update');

    $this->actingAs($user);

    $affiliate = Affiliate::create([
        'code' => 'AFF-' . Str::uuid(),
        'name' => 'Conversion Paid Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-' . Str::uuid(),
        'subject_key' => 'checkout:' . Str::uuid(),
        'status' => PendingConversion::class,
        'occurred_at' => now(),
        'subtotal_minor' => 20000,
        'total_minor' => 20000,
        'value_minor' => 20000,
        'commission_minor' => 2000,
        'commission_currency' => 'USD',
    ]);

    expect(fn (): bool => AffiliateConversionsTable::updateStatus($conversion, PaidConversion::class))
        ->toThrow(TransitionNotFound::class);
    $conversion->refresh();

    expect($conversion->status->equals(PendingConversion::class))->toBeTrue()
        ->and($conversion->approved_at)->toBeNull();

    AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class);
    $updated = AffiliateConversionsTable::updateStatus($conversion, PaidConversion::class);
    $conversion->refresh();

    expect($updated)->toBeTrue()
        ->and($conversion->status->equals(PaidConversion::class))->toBeTrue()
        ->and($conversion->approved_at)->not->toBeNull();
});
