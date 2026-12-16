<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Signals\SignalsAffiliateProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(SignalsAffiliateProducerTestCase::class);

it('records actual affiliate attribution and conversion producers once without duplicating revenue', function (): void {
    OwnerContext::withOwner(null, function (): void {
        app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
        $property = TrackedProperty::query()->create(['name' => 'Affiliate producer', 'slug' => 'affiliate-producer', 'currency' => 'MYR']);
        config()->set('signals.integrations.affiliates.tracked_property.id', $property->id);
        $affiliate = Affiliate::query()->create([
            'code' => 'SIGNALS-REAL', 'name' => 'Real Affiliate', 'status' => Active::class,
            'commission_type' => 'percentage', 'commission_rate' => 1000, 'currency' => 'MYR',
        ]);
        $cart = app('cart')->getCurrentCart();
        $cart->add('signals-affiliate-item', 'Affiliate item', 100.00, 1);
        $attributions = app(CartAttribution::class);
        $conversions = app(CartConversionRecording::class);
        $consents = app(ManageSignalConsent::class);

        $first = $attributions->attach($affiliate->id, $cart);
        expect($first)->not->toBeNull()
            ->and(AffiliateAttribution::query()->count())->toBe(1)
            ->and($property->events()->count())->toBe(0);

        request()->attributes->set('signals.consent_token', $consents->grant($property->id, 'affiliate-subject', ['analytics', 'identity_linkage', 'marketing'], CarbonImmutable::now()->addDay()));

        expect(fn () => DB::transaction(function () use ($attributions, $affiliate, $cart, $property): void {
            $attributions->attach($affiliate->id, $cart);
            expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

            throw new RuntimeException('rollback attribution signal');
        }))->toThrow(RuntimeException::class, 'rollback attribution signal');

        expect($property->events()->count())->toBe(0);
        $attribution = $attributions->attach($affiliate->id, $cart);
        $attributions->attach($affiliate->id, $cart);

        app(ProcessSignalInbox::class)->run();

        $signal = $property->events()->sole();
        expect($signal->event_name)->toBe('affiliate.attributed')
            ->and($signal->source_event_id)->toBe($attribution->id)
            ->and($signal->idempotency_key)->toBe('affiliate-attributed:' . $attribution->id);

        $payload = ['external_reference' => 'SIGNALS-REAL-CONVERSION', 'idempotency_key' => 'signals-real-conversion', 'subtotal' => 10000, 'total' => 10000];
        expect(fn () => DB::transaction(function () use ($conversions, $cart, $payload): void {
            $conversions->record($cart, $payload);

            throw new RuntimeException('rollback conversion');
        }))->toThrow(RuntimeException::class, 'rollback conversion');
        expect(AffiliateConversion::query()->count())->toBe(0)->and($property->events()->count())->toBe(1);

        $conversion = $conversions->record($cart, $payload);
        $conversions->record($cart, $payload);

        app(ProcessSignalInbox::class)->run();

        expect($conversion)->not->toBeNull()
            ->and(AffiliateConversion::query()->count())->toBe(1)
            ->and($property->events()->count())->toBe(2);
        $conversionSignal = $property->events()->where('event_name', 'affiliate.conversion.recorded')->sole();
        expect($conversionSignal->source_event_id)->toBe($conversion->id)
            ->and($conversionSignal->idempotency_key)->toBe('affiliate-conversion:' . $conversion->id)
            ->and((int) $property->events()->sum('revenue_minor'))->toBe(0);

        $consents->withdraw($property->id, 'affiliate-subject');
        $conversions->record($cart, [...$payload, 'external_reference' => 'SIGNALS-REVOKED', 'idempotency_key' => 'signals-revoked']);
        expect(AffiliateConversion::query()->count())->toBe(2)->and($property->events()->count())->toBe(2);
    });
});
