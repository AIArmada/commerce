<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventAudienceProfile;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
});

it('exposes session-scoped relations for inherited event features', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
    ]);
    $session = EventSession::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);

    $policy = EventAccessPolicy::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
    ]);
    $audience = EventAudienceProfile::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
    ]);
    $taxonomy = EventTaxonomy::factory()->create();
    $term = EventTerm::factory()->create([
        'event_taxonomy_id' => $taxonomy->id,
    ]);
    $classification = EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $term->id,
    ]);
    $expression = EventTimeExpression::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
    ]);
    expect($session->accessPolicies->modelKeys())->toBe([$policy->getKey()])
        ->and($session->audienceProfiles->modelKeys())->toBe([$audience->getKey()])
        ->and($session->classifications->modelKeys())->toBe([$classification->getKey()])
        ->and($session->timeExpressions->modelKeys())->toBe([$expression->getKey()]);
});

it('keeps primary classifications exclusive within each event scope', function (): void {
    $event = Event::factory()->create();
    $taxonomy = EventTaxonomy::factory()->create();
    $firstTerm = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    $secondTerm = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);

    $first = EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $firstTerm->id,
        'is_primary' => true,
    ]);

    $second = EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $secondTerm->id,
        'is_primary' => true,
    ]);

    expect(EventClassification::query()->where('event_id', $event->id)->where('is_primary', true)->pluck('id')->all())
        ->toBe([$second->getKey()])
        ->and($first->fresh()->is_primary)->toBeFalse();
});
