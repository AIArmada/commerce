<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Events\AffiliateAttributed;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Attribution\FeatureServiceProvider;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    config(['affiliates.accounting.single_payer_reference' => 'test-payer']);
    (new FeatureServiceProvider(app()))->register();
    (new AIArmada\Affiliates\Features\Identity\FeatureServiceProvider(app()))->register();
    (new AIArmada\Affiliates\Features\Conversions\FeatureServiceProvider(app()))->register();

    Schema::dropIfExists('affiliate_conversions');
    Schema::dropIfExists('affiliate_attributions');
    Schema::dropIfExists('affiliates');

    Schema::create('affiliates', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('code')->unique();
        $table->string('handle', 40)->unique();
        $table->string('name');
        $table->string('status')->default(Active::class);
        $table->string('commission_type')->default(CommissionType::Percentage->value);
        $table->unsignedInteger('commission_rate')->default(1000);
        $table->string('currency', 3)->default('MYR');
        $table->string('default_voucher_code')->nullable();
        $table->jsonb('metadata')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->timestamps();
    });

    Schema::create('affiliate_attributions', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->foreignUuid('affiliate_id');
        $table->string('affiliate_code');
        $table->string('subject_key')->nullable();
        $table->string('subject_instance')->nullable();
        $table->string('cart_identifier')->nullable()->index();
        $table->string('cart_instance')->default('default');
        $table->string('cookie_value')->nullable()->index();
        $table->string('voucher_code')->nullable();
        $table->string('source')->nullable();
        $table->string('medium')->nullable();
        $table->string('campaign')->nullable();
        $table->string('term')->nullable();
        $table->string('content')->nullable();
        $table->text('landing_url')->nullable();
        $table->text('referrer_url')->nullable();
        $table->foreignUuid('user_id')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->jsonb('metadata')->nullable();
        $table->timestamp('last_seen_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });

    Schema::create('affiliate_conversions', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('payer_reference');
        $table->foreignUuid('affiliate_id');
        $table->foreignUuid('affiliate_attribution_id')->nullable();
        $table->string('affiliate_code');
        $table->string('subject_key')->nullable();
        $table->string('subject_instance')->nullable();
        $table->string('voucher_code')->nullable();
        $table->string('external_reference')->nullable();
        $table->string('conversion_type')->nullable();
        $table->unsignedBigInteger('subtotal_minor')->default(0);
        $table->unsignedBigInteger('value_minor')->default(0);
        $table->unsignedBigInteger('commission_minor')->default(0);
        $table->string('commission_currency', 3)->default('MYR');
        $table->string('status')->default(ApprovedConversion::class);
        $table->string('channel')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->jsonb('metadata')->nullable();
        $table->timestamp('occurred_at')->nullable();
        $table->timestamp('approved_at')->nullable();
        $table->timestamp('rejected_at')->nullable();
        $table->timestamp('reversed_at')->nullable();
        $table->timestamp('paid_at')->nullable();
        $table->timestamps();
    });
});

it('records an affiliate attributed signal for the matching owner property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Affiliate Other Owner',
        'email' => 'affiliate-other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Affiliate Property',
        'slug' => 'owner-a-affiliate-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Affiliate Property',
            'slug' => 'owner-b-affiliate-property',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $affiliate = Affiliate::query()->create([
        'code' => 'USTAZ-ALI',
        'name' => 'Ustaz Ali',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'event:ramadan-series',
        'subject_instance' => 'share-link',
        'cart_identifier' => 'share-visit-001',
        'cart_instance' => 'share',
        'cookie_value' => 'cookie-share-001',
        'voucher_code' => 'DAKWAH10',
        'source' => 'whatsapp',
        'medium' => 'share',
        'campaign' => 'ramadan-series',
        'term' => 'halaqah',
        'content' => 'poster',
        'landing_url' => '/events/ramadan-series',
        'referrer_url' => 'https://wa.me/community',
        'user_id' => $owner->getKey(),
        'last_seen_at' => now(),
    ]);
    $attribution->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $source = new AffiliateAttributed($affiliate->toData(), $attribution->toData());
    config()->set('signals.integrations.affiliates.tracked_property.id', (string) Str::uuid7());
    Event::dispatch($source);
    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

    config()->set('signals.integrations.affiliates.tracked_property.id', $property->id);
    Event::dispatch($source);

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('affiliate.attributed')
        ->and($event->event_category)->toBe('acquisition')
        ->and($event->signal_session_id)->not->toBeNull()
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->source)->toBe('whatsapp')
        ->and($event->medium)->toBe('share')
        ->and($event->campaign)->toBe('ramadan-series')
        ->and($event->path)->toBe('/events/ramadan-series')
        ->and($event->referrer)->toBe('https://wa.me/community')
        ->and($event->properties)->toMatchArray([
            'attribution_id' => $attribution->id,
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => 'USTAZ-ALI',
            'subject_key' => 'event:ramadan-series',
            'subject_instance' => 'share-link',
            'voucher_code' => 'DAKWAH10',
        ])
        ->and($event->properties)->not->toHaveKey('cookie_value')
        ->and($event->idempotency_key)->toBe('affiliate-attributed:' . $attribution->id)
        ->and($event->source_event_id)->toBe($attribution->id);

    Event::dispatch($source);
    expect(SignalEvent::query()->withoutOwnerScope()->sole()->id)->toBe($event->id);
});

it('records an affiliate conversion signal for the matching owner property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Affiliate Conversion Other Owner',
        'email' => 'affiliate-conversion-other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Affiliate Conversion Property',
        'slug' => 'owner-a-affiliate-conversion-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Affiliate Conversion Property',
            'slug' => 'owner-b-affiliate-conversion-property',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $affiliate = Affiliate::query()->create([
        'code' => 'USTAZ-ZAYN',
        'name' => 'Ustaz Zayn',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 800,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'event:weekly-tafsir',
        'subject_instance' => 'share-link',
        'cart_identifier' => 'share-conversion-001',
        'cart_instance' => 'share',
        'source' => 'telegram',
        'medium' => 'share',
        'campaign' => 'weekly-tafsir',
        'term' => 'series',
        'content' => 'caption',
        'landing_url' => '/events/weekly-tafsir',
        'referrer_url' => 'https://t.me/majlis',
        'user_id' => $owner->getKey(),
        'last_seen_at' => now(),
    ]);
    $attribution->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $conversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_attribution_id' => $attribution->getKey(),
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'event:weekly-tafsir',
        'subject_instance' => 'share-link',
        'voucher_code' => 'TAFSIR15',
        'external_reference' => 'REG-SHARE-1001',
        'conversion_type' => 'registration',
        'subtotal_minor' => 32000,
        'value_minor' => 28000,
        'commission_minor' => 2800,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'channel' => 'share',
        'occurred_at' => now(),
    ]);
    $conversion->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    Event::dispatch(new AffiliateConversionRecorded(
        $conversion->toData(),
    ));

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('affiliate.conversion.recorded')
        ->and($event->event_category)->toBe('conversion')
        ->and($event->signal_session_id)->not->toBeNull()
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->revenue_minor)->toBe(0)
        ->and($event->currency)->toBe('MYR')
        ->and($event->source)->toBe('telegram')
        ->and($event->medium)->toBe('share')
        ->and($event->campaign)->toBe('weekly-tafsir')
        ->and($event->properties)->toMatchArray([
            'conversion_id' => $conversion->id,
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => 'USTAZ-ZAYN',
            'attribution_id' => $attribution->id,
            'subject_key' => 'event:weekly-tafsir',
            'subject_instance' => 'share-link',
            'voucher_code' => 'TAFSIR15',
            'external_reference' => 'REG-SHARE-1001',
            'conversion_type' => 'registration',
            'subtotal_minor' => 32000,
            'value_minor' => 28000,
            'commission_minor' => 2800,
            'status' => 'approved',
            'channel' => 'share',
        ]);
});

it('ignores forged affiliate events that target another owner model id', function (): void {
    $ownerA = User::query()->firstOrFail();
    $ownerB = User::query()->create([
        'name' => 'Affiliate Forged Other Owner',
        'email' => 'affiliate-forged-owner@example.com',
        'password' => 'secret',
    ]);

    TrackedProperty::query()->create([
        'name' => 'Owner A Property',
        'slug' => 'owner-a-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($ownerB, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Property',
            'slug' => 'owner-b-property',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $affiliateA = Affiliate::query()->create([
        'code' => 'OWNER-A-AFF',
        'name' => 'Owner A Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliateA->forceFill([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ])->save();

    $affiliateB = Affiliate::query()->create([
        'code' => 'OWNER-B-AFF',
        'name' => 'Owner B Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliateB->forceFill([
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ])->save();

    $targetAttribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliateA->getKey(),
        'affiliate_code' => $affiliateA->code,
        'subject_key' => 'event:owner-a',
        'subject_instance' => 'share',
        'cart_identifier' => 'share-a',
        'cart_instance' => 'share',
    ]);
    $targetAttribution->forceFill([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ])->save();

    Event::dispatch(new AffiliateAttributed(
        $affiliateB->toData(),
        new AffiliateAttributionData(
            id: $targetAttribution->id,
            affiliateId: $affiliateB->id,
            affiliateCode: $affiliateB->code,
            subjectKey: 'event:owner-b',
            subjectInstance: 'share',
            cartIdentifier: 'share-b',
            cartInstance: 'share',
            ownerType: $ownerB->getMorphClass(),
            ownerId: (string) $ownerB->getKey(),
        ),
    ));

    $mismatchedConversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliateA->getKey(),
        'affiliate_code' => $affiliateA->code,
        'affiliate_attribution_id' => $targetAttribution->getKey(),
        'subject_key' => 'event:owner-a',
        'subject_instance' => 'share',
        'commission_currency' => 'MYR',
    ]);
    $mismatchedConversion->forceFill([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ])->save();

    Event::dispatch(new AffiliateConversionRecorded(
        new AffiliateConversionData(
            id: $mismatchedConversion->id,
            affiliateId: $affiliateB->id,
            affiliateCode: $affiliateB->code,
            subjectKey: 'event:owner-b',
            subjectInstance: 'share',
            ownerType: $ownerB->getMorphClass(),
            ownerId: (string) $ownerB->getKey(),
        ),
    ));

    Event::dispatch(new AffiliateAttributed(
        $affiliateA->toData(),
        new AffiliateAttributionData(
            id: $targetAttribution->id,
            affiliateId: $affiliateA->id,
            affiliateCode: $affiliateA->code,
        ),
    ));

    Event::dispatch(new AffiliateConversionRecorded(
        new AffiliateConversionData(
            id: $mismatchedConversion->id,
            affiliateId: $affiliateA->id,
            affiliateCode: $affiliateA->code,
        ),
    ));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(SignalInbox::query()->withoutOwnerScope()->count())->toBe(0);
});

it('deduplicates affiliate conversion retries without collapsing distinct conversions', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Affiliate Retry Property',
        'slug' => 'affiliate-retry-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $affiliate = Affiliate::query()->create([
        'code' => 'RETRY-AFF',
        'name' => 'Retry Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $makeConversion = function (string $reference) use ($affiliate, $owner): AffiliateConversion {
        $conversion = AffiliateConversion::query()->create([
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'subject_key' => 'retry-subject',
            'subject_instance' => 'share-link',
            'external_reference' => $reference,
            'conversion_type' => 'registration',
            'subtotal_minor' => 32000,
            'value_minor' => 28000,
            'commission_minor' => 2800,
            'commission_currency' => 'MYR',
            'status' => ApprovedConversion::class,
            'channel' => 'share',
            'occurred_at' => now(),
        ]);
        $conversion->forceFill([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
        ])->save();

        return $conversion;
    };

    $first = $makeConversion('RETRY-REF-1');
    Event::dispatch(new AffiliateConversionRecorded($first->toData()));
    Event::dispatch(new AffiliateConversionRecorded($first->toData()));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'affiliate.conversion.recorded')->count())->toBe(1);

    $second = $makeConversion('RETRY-REF-2');
    Event::dispatch(new AffiliateConversionRecorded($second->toData()));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'affiliate.conversion.recorded')->count())->toBe(2);
});
