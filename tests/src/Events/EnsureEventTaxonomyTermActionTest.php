<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Taxonomy\Actions\EnsureEventTaxonomyTermAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Actions\SyncEventClassificationsAction;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;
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

it('rolls back taxonomy and term savepoints on unique violations and propagates non-duplicate query errors', function (): void {
    $action = app(EnsureEventTaxonomyTermAction::class);
    $taxonomyCode = 'raced-taxonomy-' . Str::lower(Str::random(10));
    $taxonomyCreating = 'eloquent.creating: ' . EventTaxonomy::class;

    EventFacade::listen($taxonomyCreating, static function (EventTaxonomy $taxonomy): void {
        $taxonomy->getConnection()->table($taxonomy->getTable())->insert([
            'id' => (string) Str::uuid(),
            'code' => $taxonomy->code,
            'name' => 'Raced Taxonomy',
            'is_hierarchical' => false,
            'is_active' => true,
        ]);
    });

    try {
        expect(fn () => $action->ensureTaxonomy($taxonomyCode, ['name' => 'Losing Taxonomy']))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(EventTaxonomy::query()->where('code', $taxonomyCode)->exists())->toBeFalse();
    } finally {
        EventFacade::forget($taxonomyCreating);
    }

    $taxonomy = $action->ensureTaxonomy($taxonomyCode, ['name' => 'Recovered Taxonomy']);
    $termCreating = 'eloquent.creating: ' . EventTerm::class;

    EventFacade::listen($termCreating, static function (EventTerm $term): void {
        $term->getConnection()->table($term->getTable())->insert([
            'id' => (string) Str::uuid(),
            'event_taxonomy_id' => $term->event_taxonomy_id,
            'code' => $term->code,
            'name' => 'Raced Term',
            'sort_order' => 0,
            'is_active' => true,
        ]);
    });

    try {
        expect(fn () => $action->ensureTerm($taxonomy, 'Raced Term'))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(EventTerm::query()->where('event_taxonomy_id', $taxonomy->id)->exists())->toBeFalse();
    } finally {
        EventFacade::forget($termCreating);
    }

    EventFacade::listen($taxonomyCreating, static function (EventTaxonomy $taxonomy): void {
        throw new QueryException(
            $taxonomy->getConnectionName() ?? 'testing',
            'insert into event_taxonomies',
            [],
            new PDOException('not null violation', 23502),
        );
    });

    try {
        expect(fn () => $action->ensureTaxonomy('nondup-' . Str::lower(Str::random(10)), ['name' => 'Broken']))
            ->toThrow(QueryException::class);
    } finally {
        EventFacade::forget($taxonomyCreating);
    }
});
