<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\FilamentReferences\FilamentReferencesPlugin;
use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use Filament\Panel;
use Illuminate\Validation\ValidationException;

it('registers the references resource on a panel', function (): void {
    $panel = Panel::make()->id('references-test');
    FilamentReferencesPlugin::make()->register($panel);

    expect($panel->getResources())->toContain(ReferenceResource::class);
});

it('does not register a disabled resource', function (): void {
    config()->set('filament-references.resources.references.enabled', false);
    $panel = Panel::make()->id('references-disabled');
    FilamentReferencesPlugin::make()->register($panel);

    expect($panel->getResources())->not->toContain(ReferenceResource::class);
});

it('removes mutation pages and capabilities in read-only mode', function (): void {
    config()->set('filament-references.resources.references.read_only', true);

    expect(ReferenceResource::getPages())->not->toHaveKey('create')
        ->not->toHaveKey('edit')
        ->and(ReferenceResource::canCreate())->toBeFalse()
        ->and(ReferenceResource::canEdit(new Reference))->toBeFalse()
        ->and(ReferenceResource::canDelete(new Reference))->toBeFalse()
        ->and(ReferenceResource::canDeleteAny())->toBeFalse()
        ->and(ReferenceResource::canForceDelete(new Reference))->toBeFalse()
        ->and(ReferenceResource::canForceDeleteAny())->toBeFalse()
        ->and(ReferenceResource::canRestore(new Reference))->toBeFalse()
        ->and(ReferenceResource::canRestoreAny())->toBeFalse()
        ->and(ReferenceResource::canReplicate(new Reference))->toBeFalse();
});

it('retains owner scope in the resource query', function (): void {
    config()->set('references.owner.enabled', true);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $first = OwnerContext::withOwner($ownerA, fn (): Reference => Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Owner A work',
    ]));
    $second = OwnerContext::withOwner($ownerB, fn (): Reference => Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Owner B work',
    ]));

    expect(OwnerContext::withOwner($ownerA, fn (): array => ReferenceResource::getEloquentQuery()->pluck('id')->all()))
        ->toBe([$first->id])
        ->and(OwnerContext::withOwner($ownerB, fn (): array => ReferenceResource::getEloquentQuery()->pluck('id')->all()))
        ->toBe([$second->id]);
});

it('rejects unconfigured contributor model types', function (): void {
    config()->set('references.owner.enabled', false);
    $this->actingAs(User::factory()->create());
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Work']);

    expect(fn () => ManageReferenceContributors::sync($reference, [
        'role' => 'author',
        'type' => User::class,
        'ids' => [],
    ], app(SyncReferenceContributors::class)))->toThrow(ValidationException::class);
});

it('normalizes navigation configuration and disables unsupported mutations', function (): void {
    config()->set('filament-references.navigation.sort', '81');
    config()->set('filament-references.navigation.group', []);
    expect(ReferenceResource::getNavigationSort())->toBe(81)
        ->and(ReferenceResource::getNavigationGroup())->toBeNull()
        ->and(ReferenceResource::canDeleteAny())->toBeFalse()
        ->and(ReferenceResource::canReplicate(new Reference))->toBeFalse();
});

it('ignores blank contributor allowlist entries', function (): void {
    config()->set('filament-references.features.contributor_types', [
        '' => 'Empty',
        '   ' => 'Blank',
        'no-label' => ' ',
        User::class => 'People',
    ]);

    expect(ManageReferenceContributors::types())->toBe([User::class => 'People']);
});
