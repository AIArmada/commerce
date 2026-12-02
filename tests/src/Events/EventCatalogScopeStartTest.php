<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

it('describes event start time from its earliest occurrence under strict model access', function (): void {
    config()->set('events.owner.enabled', false);

    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();
        $start = CarbonImmutable::parse('2027-01-02 09:00:00', 'UTC');

        EventOccurrence::factory()->create([
            'event_id' => $event->id,
            'starts_at' => $start->addDay(),
            'ends_at' => $start->addDay()->addHour(),
        ]);
        EventOccurrence::factory()->create([
            'event_id' => $event->id,
            'starts_at' => $start,
            'ends_at' => $start->addHour(),
        ]);

        $strict = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();

        try {
            $scope = app(CatalogApi::class)->describeScope('event', (string) $event->getKey());

            expect($scope?->startsAt?->equalTo($start))->toBeTrue();

            $unscheduled = Event::factory()->create();

            expect(app(CatalogApi::class)->describeScope('event', (string) $unscheduled->getKey())?->startsAt)->toBeNull();
        } finally {
            Model::preventAccessingMissingAttributes($strict);
        }
    });
});
