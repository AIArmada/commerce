<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Taxonomy\Actions\EnsureEventTaxonomyTermAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Actions\SyncEventClassificationsAction;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use Illuminate\Validation\ValidationException;

it('ensures a shared taxonomy term without overwriting the existing vocabulary', function (): void {
    $action = app(EnsureEventTaxonomyTermAction::class);

    $id = $action->handle('topic', 'Live Music', ['name' => 'Topics', 'is_hierarchical' => false]);
    $replayed = $action->handle('topic', 'live music', ['name' => 'Changed']);
    $other = $action->handle('genre', 'Live Music');

    $term = EventTerm::query()->findOrFail($id);

    expect($replayed)->toBe($id)
        ->and($other)->not->toBe($id)
        ->and($term->name)->toBe('Live Music')
        ->and($term->sort_order)->toBe(0)
        ->and($term->is_active)->toBeTrue()
        ->and($term->taxonomy->name)->toBe('Topics')
        ->and(EventTerm::query()->where('event_taxonomy_id', $term->event_taxonomy_id)->count())->toBe(1);
});

it('rejects invalid terms without leaving a taxonomy behind', function (): void {
    expect(fn () => app(EnsureEventTaxonomyTermAction::class)->handle('empty-topic', '  '))
        ->toThrow(InvalidArgumentException::class);

    expect(EventTaxonomy::query()->where('code', 'empty-topic')->exists())->toBeFalse();
});

it('replaces validated term metadata references without changing unrelated metadata', function (): void {
    $source = EventTaxonomy::factory()->create(['code' => 'discipline']);
    $target = EventTaxonomy::factory()->create(['code' => 'domain']);
    $term = EventTerm::factory()->create(['event_taxonomy_id' => $source->id, 'metadata' => ['other' => true]]);
    $domain = EventTerm::factory()->create(['event_taxonomy_id' => $target->id, 'is_active' => true]);
    $inactive = EventTerm::factory()->create(['event_taxonomy_id' => $target->id, 'is_active' => false]);
    $action = app(ManageEventTermAction::class);

    $action->replaceMetadataTermIds($term, 'domain_ids', [$domain->id], ['discipline'], 'domain');

    expect($term->metadata)->toBe(['other' => true, 'domain_ids' => [$domain->id]]);

    foreach ([$term->id, $inactive->id] as $invalid) {
        expect(fn () => $action->replaceMetadataTermIds($term, 'domain_ids', [$invalid], ['discipline'], 'domain'))
            ->toThrow(ValidationException::class);
    }

    expect($term->refresh()->metadata['domain_ids'])->toBe([$domain->id]);

    $action->replaceMetadataTermIds($term, 'domain_ids', [], ['discipline'], 'domain');

    expect($term->refresh()->metadata)->toBe(['other' => true]);
});

it('rolls back a classification replacement when model persistence is vetoed', function (): void {
    $event = Event::factory()->create();
    $action = app(SyncEventClassificationsAction::class);

    expect($action->handle($event, ['topic' => ['Original']]))->toBe(1);
    $original = EventClassification::query()->where('event_id', $event->id)->sole();

    EventClassification::creating(static fn (): bool => false);

    expect(fn () => $action->handle($event, ['topic' => ['Replacement']]))
        ->toThrow(RuntimeException::class, 'Event classification persistence was cancelled.');

    expect(EventClassification::query()->where('event_id', $event->id)->sole()->id)->toBe($original->id)
        ->and(EventTerm::query()->where('name', 'Replacement')->exists())->toBeFalse();
});
