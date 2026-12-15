<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsLinksProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Links\Events\LinkClickRecorded;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\LinkSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(SignalsLinksProducerTestCase::class);

function createLinksIntegrationProperty(): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Links Property',
        'slug' => 'links-property-' . uniqid(),
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
}

function createLinksIntegrationClick(array $overrides = []): array
{
    $owner = User::query()->firstOrFail();

    $link = Link::query()->create(array_merge([
        'name' => 'Camera deal',
        'slug' => 'camera-' . uniqid(),
        'destination_url' => 'https://merchant.example/camera?aff=you',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ], $overrides['link'] ?? []));

    $click = LinkClick::query()->create(array_merge([
        'link_id' => $link->getKey(),
        'occurred_at' => CarbonImmutable::now(),
        'browser' => 'Chrome',
        'os' => 'Mac',
        'device_type' => 'desktop',
        'is_bot' => false,
        'referrer' => 'https://example.com/blog',
        'utm_source' => 'newsletter',
        'utm_medium' => 'email',
        'utm_campaign' => 'may-launch',
        'owner_type' => $link->owner_type,
        'owner_id' => $link->owner_id,
    ], $overrides['click'] ?? []));

    return [$link, $click];
}

it('records a link click on the owner property and deduplicates replay', function (): void {
    $property = createLinksIntegrationProperty();
    [$link, $click] = createLinksIntegrationClick();

    Event::dispatch(new LinkClickRecorded($link, $click));

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('link.clicked')
        ->and($event->event_category)->toBe('engagement')
        ->and($event->path)->toBe('/go/' . $link->slug)
        ->and($event->referrer)->toBe('https://example.com/blog')
        ->and($event->source)->toBe('newsletter')
        ->and($event->medium)->toBe('email')
        ->and($event->campaign)->toBe('may-launch')
        ->and($event->idempotency_key)->toBe('link-click:' . $click->id)
        ->and($event->source_event_id)->toBe($click->id)
        ->and($event->properties)->toMatchArray([
            'link_id' => $link->id,
            'link_slug' => $link->slug,
            'link_name' => 'Camera deal',
            'destination_host' => 'merchant.example',
            'is_bot' => false,
            'browser' => 'Chrome',
        ]);

    Event::dispatch(new LinkClickRecorded($link, $click));

    expect(SignalEvent::query()->withoutOwnerScope()->sole()->getKey())->toBe($event->getKey());
});

it('auto-creates a links tracked property when none exists', function (): void {
    [$link, $click] = createLinksIntegrationClick();

    Event::dispatch(new LinkClickRecorded($link, $click));

    $property = TrackedProperty::query()->withoutOwnerScope()->sole();

    expect($property->slug)->toBe('commerce-links');

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1);
});

it('records nothing when the owner has ambiguous properties', function (): void {
    createLinksIntegrationProperty();
    createLinksIntegrationProperty();
    [$link, $click] = createLinksIntegrationClick();

    Event::dispatch(new LinkClickRecorded($link, $click));

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('records actual link clicks only with live consent and rolls back source and signal together', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $property = createLinksIntegrationProperty();
    $owner = User::query()->firstOrFail();
    $link = Link::query()->create([
        'name' => 'Real click producer', 'slug' => 'real-click-producer',
        'destination_url' => 'https://merchant.example/catalog',
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(),
    ]);
    $record = app(RecordLinkClick::class);
    $consent = app(ManageSignalConsent::class);

    $record->handle($link, ['user_agent' => 'Mozilla/5.0']);
    expect($link->clicks()->count())->toBe(1)->and($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'link-subject', ['analytics'], CarbonImmutable::now()->addDay()));

    expect(fn () => DB::transaction(function () use ($record, $link, $property): void {
        $record->handle($link, ['user_agent' => 'Mozilla/5.0']);
        expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

        throw new RuntimeException('rollback click and signal');
    }))->toThrow(RuntimeException::class, 'rollback click and signal');

    expect($link->clicks()->count())->toBe(1)
        ->and($link->refresh()->total_clicks)->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $transactionalObservations = 0;
    $businessNotifications = 0;
    $assertPublication = true;
    Event::listen(LinkClickRecorded::class, function (LinkClickRecorded $event) use ($property, &$transactionalObservations, &$assertPublication): void {
        if (! $assertPublication) {
            return;
        }

        expect($event->click->getConnection()->transactionLevel())->toBeGreaterThan(0)
            ->and(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);
        $transactionalObservations++;
    });
    Event::listen(LinkClicked::class, function (LinkClicked $event) use ($property, &$businessNotifications, &$assertPublication): void {
        if (! $assertPublication) {
            return;
        }

        expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(1);
        $businessNotifications++;
    });

    $click = $record->handle($link, ['user_agent' => 'Mozilla/5.0', 'ip_address' => '192.0.2.123', 'referrer' => 'https://example.com/?secret=private']);
    expect($click)->not->toBeNull()
        ->and($transactionalObservations)->toBe(1)
        ->and($businessNotifications)->toBe(1);
    $assertPublication = false;
    $click = $link->clicks()->latest('id')->firstOrFail();
    event(new LinkClickRecorded($link, $click));

    app(ProcessSignalInbox::class)->run();

    $signal = $property->events()->sole();
    expect($signal->source_event_id)->toBe($click->id)
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->idempotency_key)->toBe('link-click:' . $click->id)
        ->and($signal->referrer)->toBeNull();

    $consent->withdraw($property->id, 'link-subject');
    $record->handle($link, ['user_agent' => 'Mozilla/5.0']);
    expect($link->clicks()->count())->toBe(3)->and($property->events()->count())->toBe(1);
});

it('rejects unrelated links, mismatched owners and modified click references before recording', function (): void {
    $property = createLinksIntegrationProperty();
    [$link, $click] = createLinksIntegrationClick();
    [$otherLink] = createLinksIntegrationClick();
    $otherOwner = User::query()->create([
        'name' => 'Other Link Owner',
        'email' => 'other-link-owner@example.com',
        'password' => 'secret',
    ]);

    $otherOwnerLink = OwnerContext::withOwner($otherOwner, fn (): Link => Link::query()->create([
        'name' => 'Other owner link',
        'slug' => 'other-owner-link',
        'destination_url' => 'https://merchant.example/catalog',
        'owner_type' => $otherOwner->getMorphClass(),
        'owner_id' => $otherOwner->getKey(),
    ]));

    Event::dispatch(new LinkClickRecorded($otherLink, $click));
    Event::dispatch(new LinkClickRecorded($otherOwnerLink, $click));

    expect($property->events()->count())->toBe(0);

    $recorder = app(LinkSignalRecorder::class);
    $changed = clone $click;
    $changed->owner_id = $otherOwner->getKey();

    expect(fn () => $recorder->recordClicked($link, $changed))->toThrow(InvalidArgumentException::class);

    $changed = clone $click;
    $changed->occurred_at = null;

    expect(fn () => $recorder->recordClicked($link, $changed))->toThrow(InvalidArgumentException::class)
        ->and($property->events()->count())->toBe(0);

    Event::dispatch(new LinkClickRecorded($link, $click));

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->sole()->source_event_id)->toBe($click->id)
        ->and($property->events()->sole()->occurred_at->getTimestamp())->toBe($click->occurred_at->getTimestamp());
});
