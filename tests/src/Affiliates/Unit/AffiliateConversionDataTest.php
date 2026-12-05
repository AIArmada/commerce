<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Carbon\Carbon;
use Carbon\CarbonInterface;

test('AffiliateConversionData constructor sets properties', function (): void {
    $occurredAt = Carbon::now();
    $data = new AffiliateConversionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectType: 'event',
        subjectKey: 'event:1',
        subjectInstance: 'share',
        subjectTitleSnapshot: 'Ramadan Night',
        voucherCode: 'VOUCHER',
        externalReference: 'OUTCOME123',
        conversionType: 'registration',
        subtotalMinor: 1000,
        valueMinor: 1200,
        commissionMinor: 120,
        commissionCurrency: 'USD',
        status: 'approved',
        occurredAt: $occurredAt,
        ownerType: 'users',
        ownerId: '11111111-1111-4111-8111-000000000016',
        metadata: ['key' => 'value'],
    );

    expect($data->id)->toBe('1');
    expect($data->affiliateId)->toBe('aff1');
    expect($data->affiliateCode)->toBe('AFF1');
    expect($data->subjectType)->toBe('event');
    expect($data->subjectKey)->toBe('event:1');
    expect($data->subjectInstance)->toBe('share');
    expect($data->subjectTitleSnapshot)->toBe('Ramadan Night');
    expect($data->voucherCode)->toBe('VOUCHER');
    expect($data->externalReference)->toBe('OUTCOME123');
    expect($data->conversionType)->toBe('registration');
    expect($data->subtotalMinor)->toBe(1000);
    expect($data->valueMinor)->toBe(1200);
    expect($data->commissionMinor)->toBe(120);
    expect($data->commissionCurrency)->toBe('USD');
    expect($data->status)->toBe('approved');
    expect($data->occurredAt)->toEqual($occurredAt->toImmutable());
    $occurredAt->addDay();
    expect($data->occurredAt)->not->toEqual($occurredAt);
    expect($data->ownerType)->toBe('users');
    expect($data->ownerId)->toBe('11111111-1111-4111-8111-000000000016');
    expect($data->metadata)->toBe(['key' => 'value']);
});

test('AffiliateConversionData projects the conversion model', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'AFF1',
        'name' => 'Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'AFF1',
        'subject_type' => 'event',
        'subject_key' => 'event:1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'voucher_code' => 'VOUCHER',
        'external_reference' => 'ORD123',
        'subtotal_minor' => 1000,
        'value_minor' => 1200,
        'commission_minor' => 120,
        'commission_currency' => 'USD',
        'conversion_type' => 'registration',
        'status' => ApprovedConversion::class,
        'occurred_at' => Carbon::now(),
        'metadata' => ['key' => 'value'],
    ]);
    $conversion->forceFill([
        'owner_type' => 'users',
        'owner_id' => '11111111-1111-4111-8111-000000000016',
    ])->save();

    $data = $conversion->toData();

    expect($data->id)->toBe($conversion->id);
    expect($data->affiliateId)->toBe($affiliate->id);
    expect($data->affiliateCode)->toBe('AFF1');
    expect($data->subjectType)->toBe('event');
    expect($data->subjectKey)->toBe('event:1');
    expect($data->subjectInstance)->toBe('share');
    expect($data->subjectTitleSnapshot)->toBe('Ramadan Night');
    expect($data->voucherCode)->toBe('VOUCHER');
    expect($data->externalReference)->toBe('ORD123');
    expect($data->subtotalMinor)->toBe(1000);
    expect($data->valueMinor)->toBe(1200);
    expect($data->commissionMinor)->toBe(120);
    expect($data->commissionCurrency)->toBe('USD');
    expect($data->conversionType)->toBe('registration');
    expect($data->status)->toBe('approved');
    expect($data->occurredAt)->toBeInstanceOf(CarbonInterface::class);
    expect($data->ownerType)->toBe('users');
    expect($data->ownerId)->toBe('11111111-1111-4111-8111-000000000016');
    expect($data->metadata)->toBe(['key' => 'value']);
});

test('AffiliateConversionData toArray returns array representation', function (): void {
    $occurredAt = Carbon::now();
    $data = new AffiliateConversionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectType: 'event',
        subjectKey: 'event:1',
        subjectInstance: 'share',
        subjectTitleSnapshot: 'Ramadan Night',
        voucherCode: 'VOUCHER',
        externalReference: 'OUTCOME123',
        subtotalMinor: 1000,
        valueMinor: 1200,
        commissionMinor: 120,
        commissionCurrency: 'USD',
        conversionType: 'registration',
        status: 'approved',
        occurredAt: $occurredAt,
        ownerType: 'users',
        ownerId: '11111111-1111-4111-8111-000000000016',
        metadata: ['key' => 'value'],
    );

    $array = $data->toArray();

    expect($array['status'])->toBe('approved');

    unset($array['status']);

    expect($array)->toBe([
        'id' => '1',
        'affiliate_id' => 'aff1',
        'affiliate_code' => 'AFF1',
        'subject_type' => 'event',
        'subject_key' => 'event:1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'voucher_code' => 'VOUCHER',
        'affiliate_program_id' => null,
        'upline_levels' => null,
        'external_reference' => 'OUTCOME123',
        'conversion_type' => 'registration',
        'subtotal_minor' => 1000,
        'value_minor' => 1200,
        'commission_minor' => 120,
        'commission_currency' => 'USD',
        'occurred_at' => $occurredAt->format('c'),
        'owner_type' => 'users',
        'owner_id' => '11111111-1111-4111-8111-000000000016',
        'metadata' => ['key' => 'value'],
    ]);
});

test('AffiliateConversionData toArray handles null occurredAt', function (): void {
    $data = new AffiliateConversionData(
        id: '1',
        affiliateId: 'aff1',
        affiliateCode: 'AFF1',
        subjectKey: 'event:1',
        subjectInstance: 'share',
        voucherCode: 'VOUCHER',
        externalReference: 'OUTCOME123',
        subtotalMinor: 1000,
        valueMinor: 1200,
        commissionMinor: 120,
        commissionCurrency: 'USD',
        conversionType: 'registration',
        status: 'approved',
        occurredAt: null,
        metadata: ['key' => 'value'],
    );

    $array = $data->toArray();

    expect($array['occurred_at'])->toBeNull();
});

test('conversion snapshot is a final readonly value object', function (): void {
    $reflection = new ReflectionClass(AffiliateConversionData::class);
    expect($reflection->isFinal())->toBeTrue()
        ->and($reflection->isReadOnly())->toBeTrue()
        ->and((new AffiliateConversionData('id', 'affiliate', 'CODE'))->isPending())->toBeTrue();
});
