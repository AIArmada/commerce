<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\CreateReference;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\EditReference;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\ListReferences;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\ViewReference;
use AIArmada\FilamentReferences\Schemas\ReferenceForm;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    config()->set('filament-references.features.media', false);
    config()->set('references.owner.enabled', true);
    config()->set('references.owner.include_global', false);
});

it('creates edits lists and views reference records through Livewire', function (): void {
    Livewire::test(CreateReference::class)
        ->fillForm([
            'title' => 'A reference from the admin',
            'type' => 'book',
            'record_kind' => 'work',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $reference = Reference::query()->where('title', 'A reference from the admin')->firstOrFail();

    expect($reference->status)->toBe(ReferenceStatus::Draft);

    Livewire::test(ListReferences::class)->assertCanSeeTableRecords([$reference]);

    Livewire::test(EditReference::class, ['record' => $reference->getRouteKey()])
        ->fillForm(['title' => 'Edited reference'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($reference->refresh()->title)->toBe('Edited reference');

    Livewire::test(ViewReference::class, ['record' => $reference->getRouteKey()])
        ->assertOk()
        ->assertSee('Edited reference')
        ->callAction('transitionStatus', data: ['status' => 'published'])
        ->assertHasNoActionErrors();

    expect($reference->refresh()->status)->toBe(ReferenceStatus::Published)
        ->and($reference->published_at)->not->toBeNull();
});

it('restricts parent options by kind and current owner', function (): void {
    $otherOwner = User::factory()->create();
    $work = Reference::create(['type' => ReferenceType::Book, 'title' => 'Work']);
    $edition = Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Edition',
        'record_kind' => ReferenceRecordKind::Edition,
        'parent_id' => $work->id,
    ]);
    OwnerContext::withOwner($otherOwner, fn (): Reference => Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Foreign work',
    ]));

    expect(ReferenceForm::parentQuery('work')->count())->toBe(0)
        ->and(ReferenceForm::parentQuery('edition')->pluck('id')->all())->toBe([$work->id])
        ->and(ReferenceForm::parentQuery('part', $edition->id)->pluck('id')->all())->toBe([$work->id]);
});

it('rejects contributor changes without an explicit id set or write-owner context', function (): void {
    $contributor = User::factory()->create();
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Contributor work']);
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);

    $data = ['role' => 'author', 'type' => $type, 'ids' => [$contributor->getKey()]];
    ManageReferenceContributors::sync($reference, $data);

    expect($reference->contributorsForRole(ReferenceContributorRole::Author)->pluck('contributor_id')->all())
        ->toBe([$contributor->getKey()]);

    expect(fn () => ManageReferenceContributors::sync($reference, ['role' => 'author', 'type' => $type]))
        ->toThrow(ValidationException::class);

    $otherOwner = User::factory()->create();
    expect(fn () => OwnerContext::withOwner($otherOwner, fn () => ManageReferenceContributors::sync($reference, $data)))
        ->toThrow(AuthorizationException::class);

    expect($reference->contributors()->count())->toBe(1);

    ManageReferenceContributors::sync($reference, ['role' => 'author', 'type' => $type, 'ids' => []]);

    expect($reference->contributors()->count())->toBe(0);
});

it('fails closed when an open record page changes owner context', function (): void {
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Private reference']);
    $page = Livewire::test(ViewReference::class, ['record' => $reference->getRouteKey()])->assertOk();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(User::factory()->create()));

    $page->call('$refresh')->assertForbidden();
});
