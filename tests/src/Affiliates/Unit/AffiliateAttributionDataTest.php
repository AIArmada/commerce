<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Carbon\Carbon;
use Carbon\CarbonInterface;

test('AffiliateAttributionData constructor sets properties', function (): void {
    $expiresAt = Carbon::tomorrow();
    $data = new AffiliateAttributionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectType: 'event',
        subjectKey: 'subject1',
        subjectInstance: 'page',
        subjectTitleSnapshot: 'Ramadan Night',
        cartIdentifier: 'cart1',
        cartInstance: 'instance1',
        cookieValue: 'cookie123',
        voucherCode: 'VOUCHER',
        source: 'google',
        medium: 'cpc',
        campaign: 'summer',
        expiresAt: $expiresAt,
        ownerType: 'users',
        ownerId: '11111111-1111-4111-8111-000000000016',
        metadata: ['key' => 'value'],
    );

    expect($data->id)->toBe('1');
    expect($data->affiliateId)->toBe('aff1');
    expect($data->affiliateCode)->toBe('AFF1');
    expect($data->subjectType)->toBe('event');
    expect($data->subjectKey)->toBe('subject1');
    expect($data->subjectInstance)->toBe('page');
    expect($data->subjectTitleSnapshot)->toBe('Ramadan Night');
    expect($data->cartIdentifier)->toBe('cart1');
    expect($data->cartInstance)->toBe('instance1');
    expect($data->cookieValue)->toBe('cookie123');
    expect($data->voucherCode)->toBe('VOUCHER');
    expect($data->source)->toBe('google');
    expect($data->medium)->toBe('cpc');
    expect($data->campaign)->toBe('summer');
    expect($data->expiresAt)->toEqual($expiresAt->toImmutable());
    $expiresAt->addDay();
    expect($data->expiresAt)->not->toEqual($expiresAt);
    expect($data->ownerType)->toBe('users');
    expect($data->ownerId)->toBe('11111111-1111-4111-8111-000000000016');
    expect($data->metadata)->toBe(['key' => 'value']);
});

test('AffiliateAttributionData projects an attribution model', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'AFF1',
        'name' => 'Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $attribution = AffiliateAttribution::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'AFF1',
        'subject_type' => 'event',
        'subject_key' => 'event:1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'cart_identifier' => 'cart1',
        'cart_instance' => 'instance1',
        'cookie_value' => 'cookie123',
        'voucher_code' => 'VOUCHER',
        'affiliate_program_id' => null,
        'commission_override' => null,
        'upline_levels' => null,
        'source' => 'google',
        'medium' => 'cpc',
        'campaign' => 'summer',
        'expires_at' => Carbon::tomorrow(),
        'metadata' => ['key' => 'value'],
    ]);
    $attribution->forceFill([
        'owner_type' => 'users',
        'owner_id' => '11111111-1111-4111-8111-000000000016',
    ])->save();

    $data = $attribution->toData();

    expect($data->id)->toBe($attribution->id);
    expect($data->affiliateId)->toBe($affiliate->id);
    expect($data->affiliateCode)->toBe('AFF1');
    expect($data->subjectType)->toBe('event');
    expect($data->subjectKey)->toBe('event:1');
    expect($data->subjectInstance)->toBe('share');
    expect($data->subjectTitleSnapshot)->toBe('Ramadan Night');
    expect($data->cartIdentifier)->toBe('cart1');
    expect($data->cartInstance)->toBe('instance1');
    expect($data->cookieValue)->toBe('cookie123');
    expect($data->voucherCode)->toBe('VOUCHER');
    expect($data->source)->toBe('google');
    expect($data->medium)->toBe('cpc');
    expect($data->campaign)->toBe('summer');
    expect($data->expiresAt)->toBeInstanceOf(CarbonInterface::class);
    expect($data->ownerType)->toBe('users');
    expect($data->ownerId)->toBe('11111111-1111-4111-8111-000000000016');
    expect($data->metadata)->toBe(['key' => 'value']);
});

test('AffiliateAttributionData toArray returns array representation', function (): void {
    $expiresAt = Carbon::tomorrow();
    $data = new AffiliateAttributionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectType: 'event',
        subjectKey: 'subject1',
        subjectInstance: 'page',
        subjectTitleSnapshot: 'Ramadan Night',
        cartIdentifier: 'cart1',
        cartInstance: 'instance1',
        cookieValue: 'cookie123',
        voucherCode: 'VOUCHER',
        source: 'google',
        medium: 'cpc',
        campaign: 'summer',
        expiresAt: $expiresAt,
        ownerType: 'users',
        ownerId: '11111111-1111-4111-8111-000000000016',
        metadata: ['key' => 'value'],
    );

    $array = $data->toArray();

    expect($array)->toBe([
        'id' => '1',
        'affiliate_id' => 'aff1',
        'affiliate_code' => 'AFF1',
        'subject_type' => 'event',
        'subject_key' => 'subject1',
        'subject_instance' => 'page',
        'subject_title_snapshot' => 'Ramadan Night',
        'cart_identifier' => 'cart1',
        'cart_instance' => 'instance1',
        'cookie_value' => 'cookie123',
        'voucher_code' => 'VOUCHER',
        'affiliate_program_id' => null,
        'commission_override' => null,
        'upline_levels' => null,
        'source' => 'google',
        'medium' => 'cpc',
        'campaign' => 'summer',
        'expires_at' => $expiresAt->format('c'),
        'owner_type' => 'users',
        'owner_id' => '11111111-1111-4111-8111-000000000016',
        'metadata' => ['key' => 'value'],
    ]);
});

test('AffiliateAttributionData toArray handles null expiresAt', function (): void {
    $data = new AffiliateAttributionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectKey: 'subject1',
        subjectInstance: 'page',
        cartIdentifier: 'cart1',
        cartInstance: 'instance1',
        cookieValue: 'cookie123',
        voucherCode: 'VOUCHER',
        source: 'google',
        medium: 'cpc',
        campaign: 'summer',
        expiresAt: null,
        metadata: ['key' => 'value'],
    );

    $array = $data->toArray();

    expect($array['expires_at'])->toBeNull();
});
