<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Events\CartAbandoned;
use AIArmada\Cart\Events\CartCheckoutStarted;
use AIArmada\Cart\Events\CartSnapshotSynced;
use AIArmada\Cart\Events\HighValueCartDetected;
use AIArmada\Cart\Features\LiveCart\Persistence\DatabaseStorage;
use AIArmada\Cart\Features\Snapshots\Actions\MarkCartAbandoned;
use AIArmada\Cart\Features\Snapshots\Actions\StartCartCheckout;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Persistence\NormalizedCartSynchronizer;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsCartSnapshotTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(SignalsCartSnapshotTestCase::class);

it('records actual committed cart snapshots and lifecycle transitions once per occurrence with live consent', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $owner = User::query()->firstOrFail();
    $other = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner, $other): void {
        $property = TrackedProperty::query()->create(['name' => 'Snapshot signals', 'slug' => 'snapshot-signals', 'currency' => 'MYR']);
        $otherProperty = OwnerContext::withOwner($other, fn (): TrackedProperty => TrackedProperty::query()->create(['name' => 'Other snapshots', 'slug' => 'other-snapshots', 'currency' => 'MYR']));
        config()->set('signals.integrations.filament_cart.tracked_property.id', $property->id);

        $cart = new Cart((new DatabaseStorage(DB::connection()))->withOwner($owner), 'snapshot-consent', events: null);
        $sync = app(NormalizedCartSynchronizer::class);
        $consents = app(ManageSignalConsent::class);
        $cart->add('low', 'Low', 100, 1);
        $sync->syncFromCart($cart);
        expect($property->events()->count())->toBe(0);

        request()->attributes->set('signals.consent_token', $consents->grant($property->id, 'snapshot-subject', ['analytics'], CarbonImmutable::now()->addDay()));
        $observed = [];

        foreach ([CartSnapshotSynced::class, HighValueCartDetected::class, CartCheckoutStarted::class, CartAbandoned::class] as $class) {
            Event::listen($class, function (object $event) use (&$observed): void {
                $observed[] = $event;
            });
        }

        expect(fn () => DB::transaction(function () use ($cart, $sync, $property): void {
            $cart->add('rolled-back', 'Rolled back', 1500, 1);
            $sync->syncFromCart($cart);
            expect($property->events()->count())->toBe(0);

            throw new RuntimeException('rollback snapshot');
        }))->toThrow(RuntimeException::class, 'rollback snapshot');

        expect($observed)->toBe([])
            ->and($property->events()->count())->toBe(0);

        $cart = new Cart((new DatabaseStorage(DB::connection()))->withOwner($owner), 'snapshot-consent', events: null);
        $cart->add('first', 'First', 1500, 1);
        $sync->syncFromCart($cart);
        $cart->remove('first');
        $sync->syncFromCart($cart);
        $cart->add('second', 'Second', 1500, 1);
        $sync->syncFromCart($cart);

        $snapshot = CartSnapshot::query()->where('identifier', 'snapshot-consent')->sole();
        $start = app(StartCartCheckout::class);
        $start->execute($snapshot);
        $start->execute($snapshot);
        $snapshot->refresh()->update(['last_activity_at' => CarbonImmutable::now()->subHour()]);
        $marker = app(MarkCartAbandoned::class);
        expect($marker->execute($snapshot->id, CarbonImmutable::now()->subMinutes(30)))->toBeTrue()
            ->and($marker->execute($snapshot->id, CarbonImmutable::now()->subMinutes(30)))->toBeFalse();

        app(ProcessSignalInbox::class)->run();

        $firstDelivery = $property->events()->get();
        expect($firstDelivery->where('event_name', 'cart.snapshot.synced'))->toHaveCount(3)
            ->and($firstDelivery->where('event_name', 'cart.high_value.detected'))->toHaveCount(2)
            ->and($firstDelivery->where('event_name', 'cart.checkout.started'))->toHaveCount(1)
            ->and($firstDelivery->where('event_name', 'cart.abandoned'))->toHaveCount(1)
            ->and($firstDelivery->pluck('source_event_id')->unique())->toHaveCount(7)
            ->and($firstDelivery->sum('revenue_minor'))->toBe(0)
            ->and($observed)->toHaveCount(7);

        foreach ($observed as $event) {
            Event::dispatch($event);
        }

        $ids = $firstDelivery->pluck('id')->sort()->values()->all();
        expect($property->events()->pluck('id')->sort()->values()->all())->toBe($ids);

        $consents->withdraw($property->id, 'snapshot-subject');
        $cart->add('withdrawn', 'Withdrawn', 100, 1);
        $sync->syncFromCart($cart);

        expect($cart->has('withdrawn'))->toBeTrue()
            ->and($property->events()->pluck('id')->sort()->values()->all())->toBe($ids)
            ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $otherProperty->id)->count())->toBe(0);
    });
});
