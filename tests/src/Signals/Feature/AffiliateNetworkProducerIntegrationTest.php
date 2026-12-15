<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\ApplicationSubmitted;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Events\OfferCreated;
use AIArmada\AffiliateNetwork\Events\OfferUpdated;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApplyToOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsAffiliateNetworkProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\AffiliateNetworkSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(SignalsAffiliateNetworkProducerTestCase::class);

it('records real merchant network producers with canonical source ownership and deduplicates replay without recognizing network revenue', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $merchant = User::query()->firstOrFail();
    $other = User::factory()->create();

    OwnerContext::withOwner($merchant, function () use ($merchant, $other): void {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => 'signals-network.example']);
        $property = TrackedProperty::query()->create(['name' => 'Network signals', 'slug' => 'network-signals', 'currency' => 'MYR']);
        $otherProperty = OwnerContext::withOwner($other, fn (): TrackedProperty => TrackedProperty::query()->create(['name' => 'Other merchant', 'slug' => 'other-network', 'currency' => 'MYR']));
        config()->set('signals.integrations.affiliate_network.tracked_property.id', $property->id);
        $consents = app(ManageSignalConsent::class);
        $create = app(CreateOffer::class);
        $data = ['name' => 'Unconsented offer', 'status' => 'published', 'requires_approval' => false, 'currency' => 'MYR', 'rate_base_bp' => 1000];
        $create->execute($site->toRecord(), $data);
        expect($property->events()->count())->toBe(0);

        request()->attributes->set('signals.consent_token', $consents->grant($property->id, 'network-subject', ['analytics'], CarbonImmutable::now()->addDay()));
        expect(fn () => DB::transaction(function () use ($create, $site, $data, $property): void {
            $create->execute($site->toRecord(), [...$data, 'name' => 'Rolled back offer']);
            expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

            throw new RuntimeException('rollback network offer');
        }))->toThrow(RuntimeException::class, 'rollback network offer');
        expect($property->events()->count())->toBe(0);

        $observed = [];
        foreach ([OfferCreated::class, OfferUpdated::class, ApplicationSubmitted::class, ApplicationApproved::class, NetworkConversionRecorded::class] as $class) {
            Event::listen($class, function (object $event) use (&$observed): void {
                $observed[] = $event;
            });
        }

        $offer = $create->execute($site->toRecord(), [...$data, 'name' => 'Consented offer']);

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->where('event_name', 'offer.created')->count())->toBe(1);
        $recorder = app(AffiliateNetworkSignalRecorder::class);
        $created = $observed[0];
        expect($created)->toBeInstanceOf(OfferCreated::class)
            ->and($recorder->recordOfferCreated($created))->not->toBeNull();
        $forged = new OfferCreated($offer->id, $site->id, $offer->name, $offer->slug, $offer->status->value, $offer->created_at->toIso8601String(), $other->getMorphClass(), $other->getKey());
        expect($recorder->recordOfferCreated($forged))->toBeNull()
            ->and($recorder->recordOfferCreated(new OfferCreated((string) Str::uuid7(), $site->id, $offer->name, $offer->slug, $offer->status->value, $offer->created_at->toIso8601String(), $merchant->getMorphClass(), $merchant->getKey())))->toBeNull();

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->where('event_name', 'offer.created')->sole()->source_event_id)->toBe($offer->id);

        $offer = app(UpdateOffer::class)->execute($offer, ['name' => 'Updated offer']);
        $offer = app(UpdateOffer::class)->execute($offer, ['name' => 'Updated offer again']);
        $updates = array_values(array_filter($observed, fn (object $event): bool => $event instanceof OfferUpdated));
        expect($updates)->toHaveCount(2)
            ->and($updates[0]->occurrenceId)->not->toBe($updates[1]->occurrenceId);
        app(ProcessSignalInbox::class)->run();

        expect($property->events()->where('event_name', 'offer.updated')->count())->toBe(2);
        $recorder->recordOfferUpdated($updates[1]);

        $affiliate = Affiliate::forceCreate([
            'code' => 'SIGNALS-NETWORK', 'handle' => 'signals-network', 'name' => 'Network affiliate',
            'status' => 'active', 'commission_type' => 'percentage', 'commission_rate' => 1000, 'currency' => 'MYR',
            'owner_type' => $merchant->getMorphClass(), 'owner_id' => $merchant->getKey(),
        ]);
        $application = app(ApplyToOffer::class)->execute($offer->id, $affiliate->id);
        $leg = app(RecordNetworkConversion::class)->execute($offer->id, $affiliate->id, 10000, 'MYR', 'signals-network-conversion', externalCommission: externalNetworkCommission($offer->id, 'signals-network-conversion', 1000, 'MYR'));
        app(RecordNetworkConversion::class)->execute($offer->id, $affiliate->id, 10000, 'MYR', 'signals-network-conversion', externalCommission: externalNetworkCommission($offer->id, 'signals-network-conversion', 1000, 'MYR'));
        app(ProcessSignalInbox::class)->run();
        expect($property->events()->where('event_name', 'application.submitted')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'application.approved')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'network.conversion.recorded')->count())->toBe(1);
        $conversion = new NetworkConversionRecorded($leg->toSnapshot(), 999999, 'USD');
        expect($recorder->recordNetworkConversion($conversion))->not->toBeNull()
            ->and($property->events()->where('event_name', 'network.conversion.recorded')->sole()->source_event_id)->toBe($leg->id);

        $events = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->get();
        expect($events->where('event_name', 'offer.created'))->toHaveCount(1)
            ->and($events->where('event_name', 'offer.updated'))->toHaveCount(2)
            ->and($events->where('event_name', 'application.submitted'))->toHaveCount(1)
            ->and($events->where('event_name', 'application.approved'))->toHaveCount(1)
            ->and($events->where('event_name', 'network.conversion.recorded'))->toHaveCount(1)
            ->and($events->sum('revenue_minor'))->toBe(0)
            ->and($events->whereNull('source_event_id'))->toHaveCount(0)
            ->and($events->where('event_name', 'application.submitted')->sole()->properties['subject_id'])->toBe($application->id)
            ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $otherProperty->id)->count())->toBe(0);

        expect($events->where('event_category', 'affiliate_network'))->toHaveCount(6);
        $beforeWithdrawal = $events->pluck('id')->sort()->values()->all();
        $consents->withdraw($property->id, 'network-subject');
        expect(app(ConsentRead::class)->allows($property->id))->toBeFalse();
        $offer = app(UpdateOffer::class)->execute($offer, ['name' => 'After withdrawal']);
        $afterWithdrawal = end($observed);
        expect($offer->name)->toBe('After withdrawal')
            ->and($afterWithdrawal)->toBeInstanceOf(OfferUpdated::class)
            ->and($recorder->recordOfferUpdated($afterWithdrawal))->toBeNull()
            ->and($property->events()->pluck('id')->sort()->values()->all())->toBe($beforeWithdrawal);
    });
});
