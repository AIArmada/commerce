<?php

declare(strict_types=1);

use AIArmada\Events\Features\Taxonomy\Actions\EnsureEventTaxonomyTermAction;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;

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
