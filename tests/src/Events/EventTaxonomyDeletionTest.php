<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Taxonomy\Models\EventTermPolicy;
use Illuminate\Validation\ValidationException;

it('rejects deleting a shared taxonomy referenced by another owner without removing classifications', function (): void {
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();

    $taxonomy = EventTaxonomy::factory()->create();
    $term = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);

    $event = OwnerContext::withOwner($otherOwner, fn (): Event => Event::factory()->create());
    $classification = OwnerContext::withOwner($otherOwner, fn (): EventClassification => EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $term->id,
    ]));

    OwnerContext::withOwner($owner, function () use ($taxonomy): void {
        expect(fn () => $taxonomy->delete())->toThrow(ValidationException::class);
    });

    expect(EventClassification::query()->withoutOwnerScope()->whereKey($classification->getKey())->exists())->toBeTrue()
        ->and(EventTaxonomy::query()->whereKey($taxonomy->getKey())->exists())->toBeTrue()
        ->and(EventTerm::query()->whereKey($term->getKey())->exists())->toBeTrue();

    OwnerContext::withOwner($otherOwner, fn (): ?bool => $classification->delete());

    OwnerContext::withOwner($owner, function () use ($taxonomy): void {
        expect($taxonomy->delete())->toBeTrue();
    });

    expect(EventTaxonomy::query()->whereKey($taxonomy->getKey())->exists())->toBeFalse()
        ->and(EventTerm::query()->whereKey($term->getKey())->exists())->toBeFalse();
});

it('rejects deleting a term whose subtree has classifications in any owner scope', function (): void {
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();

    $taxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $root = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    $child = EventTerm::factory()->create([
        'event_taxonomy_id' => $taxonomy->id,
        'parent_id' => $root->id,
    ]);

    EventTermPolicy::query()->create([
        'event_term_id' => $root->id,
        'policy_code' => 'visible',
    ]);

    $event = OwnerContext::withOwner($otherOwner, fn (): Event => Event::factory()->create());
    $classification = OwnerContext::withOwner($otherOwner, fn (): EventClassification => EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $child->id,
    ]));

    OwnerContext::withOwner($owner, function () use ($root): void {
        expect(fn () => $root->delete())->toThrow(ValidationException::class);
    });

    expect(EventClassification::query()->withoutOwnerScope()->whereKey($classification->getKey())->exists())->toBeTrue()
        ->and(EventTerm::query()->whereKey([$root->getKey(), $child->getKey()])->count())->toBe(2);

    OwnerContext::withOwner($otherOwner, fn (): ?bool => $classification->delete());

    OwnerContext::withOwner($owner, function () use ($root): void {
        expect($root->delete())->toBeTrue();
    });

    expect(EventTerm::query()->whereKey([$root->getKey(), $child->getKey()])->exists())->toBeFalse()
        ->and(EventTermPolicy::query()->where('event_term_id', $root->getKey())->exists())->toBeFalse();
});

it('eager loads parent and children relationships across terms', function (): void {
    $taxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $root = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id, 'name' => 'Root']);
    $first = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id, 'parent_id' => $root->id, 'name' => 'First']);
    $second = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id, 'parent_id' => $root->id, 'name' => 'Second']);

    $terms = EventTerm::query()
        ->with(['parent', 'children'])
        ->whereKey([$root->getKey(), $first->getKey(), $second->getKey()])
        ->get()
        ->keyBy(static fn (EventTerm $term): string => (string) $term->getKey());

    expect($terms[$first->getKey()]->parent?->getKey())->toBe($root->getKey())
        ->and($terms[$second->getKey()]->parent?->getKey())->toBe($root->getKey())
        ->and($terms[$root->getKey()]->children->modelKeys())->toEqualCanonicalizing([$first->getKey(), $second->getKey()]);
});

it('allows deleting an unreferenced term while a sibling term stays referenced', function (): void {
    $owner = User::factory()->create();
    $taxonomy = EventTaxonomy::factory()->create();
    $referenced = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    $unused = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);

    $event = OwnerContext::withOwner($owner, fn (): Event => Event::factory()->create());
    $classification = OwnerContext::withOwner($owner, fn (): EventClassification => EventClassification::factory()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $referenced->id,
    ]));

    OwnerContext::withOwner($owner, function () use ($unused): void {
        expect($unused->delete())->toBeTrue();
    });

    expect(EventTerm::query()->whereKey($unused->getKey())->exists())->toBeFalse()
        ->and(EventClassification::query()->withoutOwnerScope()->whereKey($classification->getKey())->exists())->toBeTrue();
});
