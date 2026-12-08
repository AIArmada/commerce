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
use AIArmada\FilamentReferences\Schemas\ReferenceInfolist;
use AIArmada\FilamentReferences\Support\FormValidation;
use AIArmada\FilamentReferences\Support\ReferencePresentation;
use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferencePartType;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use Filament\Facades\Filament;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
        ->and(ReferenceForm::parentQuery(ReferenceRecordKind::Edition)->pluck('id')->all())->toBe([$work->id])
        ->and(ReferenceForm::parentQuery('part', $edition->id)->pluck('id')->all())->toBe([$work->id]);
});

it('rejects contributor changes without an explicit id set or write-owner context', function (): void {
    $contributor = User::factory()->create();
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Contributor work']);
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);

    $data = ['role' => 'author', 'type' => $type, 'ids' => [$contributor->getKey()]];
    app(ManageReferenceContributors::class)->sync($reference, $data);

    expect($reference->contributorsForRole(ReferenceContributorRole::Author)->pluck('contributor_id')->all())
        ->toBe([$contributor->getKey()]);

    expect(fn () => app(ManageReferenceContributors::class)->sync($reference, ['role' => 'author', 'type' => $type]))
        ->toThrow(ValidationException::class);

    expect(fn () => app(ManageReferenceContributors::class)->sync($reference, array_replace($data, ['role' => ['author']])))->toThrow(ValidationException::class)
        ->and(fn () => app(ManageReferenceContributors::class)->sync($reference, array_replace($data, ['type' => [$type]])))->toThrow(ValidationException::class)
        ->and(fn () => app(ManageReferenceContributors::class)->sync($reference, array_replace($data, ['ids' => [[$contributor->getKey()]]])))->toThrow(ValidationException::class);

    expect(fn () => app(ManageReferenceContributors::class)->sync($reference, array_replace($data, ['ids' => array_fill(0, 501, $contributor->getKey())])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(ManageReferenceContributors::class)->sync($reference, array_replace($data, ['ids' => ['unexpected' => $contributor->getKey()]])))
        ->toThrow(ValidationException::class);

    $otherOwner = User::factory()->create();
    expect(fn () => OwnerContext::withOwner($otherOwner, fn () => app(ManageReferenceContributors::class)->sync($reference, $data)))
        ->toThrow(AuthorizationException::class);

    expect($reference->contributors()->count())->toBe(1);

    app(ManageReferenceContributors::class)->sync($reference, ['role' => 'author', 'type' => $type, 'ids' => []]);

    expect($reference->contributors()->count())->toBe(0);
});

it('resolves the contributor write dependency only after authorization and validation', function (): void {
    $contributor = User::factory()->create();
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Contributor dependency']);
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);

    $resolutions = 0;
    $action = new ManageReferenceContributors(function () use (&$resolutions): SyncReferenceContributors {
        $resolutions++;

        return app(SyncReferenceContributors::class);
    });
    $data = ['role' => 'author', 'type' => $type, 'ids' => [$contributor->getKey()]];

    expect(fn () => $action->sync($reference, ['role' => 'author', 'type' => $type]))
        ->toThrow(ValidationException::class);
    config()->set('filament-references.resources.references.read_only', true);
    expect(fn () => $action->sync($reference, $data))->toThrow(HttpException::class);
    expect($resolutions)->toBe(0);

    config()->set('filament-references.resources.references.read_only', false);
    $action->sync($reference, $data);

    expect($resolutions)->toBe(1)
        ->and($reference->contributorsForRole(ReferenceContributorRole::Author)->pluck('contributor_id')->all())
        ->toBe([$contributor->getKey()]);
});

it('fails closed when an open record page changes owner context', function (string $pageClass): void {
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Private reference']);
    $page = Livewire::test($pageClass, ['record' => $reference->getRouteKey()])->assertOk();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(User::factory()->create()));

    $page->call('$refresh')->assertNotFound();
})->with([ViewReference::class, EditReference::class]);

it('does not expose or execute write actions on read-only pages', function (): void {
    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Read-only work']);
    $contributor = User::factory()->create();
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);
    config()->set('filament-references.resources.references.read_only', true);

    $page = Livewire::test(ViewReference::class, ['record' => $reference->getRouteKey()])
        ->assertActionHidden('transitionStatus')
        ->assertActionHidden('syncContributors')
        ->assertActionHidden('delete');

    $page->call('mountAction', 'transitionStatus');
    $page->call('callMountedAction');
    expect($reference->refresh()->status)->toBe(ReferenceStatus::Draft);

    expect(fn () => app(ManageReferenceContributors::class)->sync($reference, [
        'role' => 'author',
        'type' => $type,
        'ids' => [$contributor->getKey()],
    ]))->toThrow(HttpException::class);
    expect($reference->contributors()->count())->toBe(0);
});

it('validates role restrictions and case-insensitive duplicate contributor UUIDs', function (): void {
    $work = Reference::create(['type' => ReferenceType::Book, 'title' => 'Work']);
    $edition = Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Edition',
        'record_kind' => ReferenceRecordKind::Edition,
        'parent_id' => $work->id,
    ]);
    $contributor = User::factory()->create();
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);

    try {
        app(ManageReferenceContributors::class)->sync($edition, ['role' => 'author', 'type' => $type, 'ids' => [$contributor->getKey()]]);
        $this->fail('An edition accepted an author.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('role');
    }

    try {
        app(ManageReferenceContributors::class)->sync($work, [
            'role' => 'author',
            'type' => $type,
            'ids' => [$contributor->getKey(), mb_strtoupper($contributor->getKey())],
        ]);
        $this->fail('Duplicate contributor identities were accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('ids.0');
    }

    expect($work->contributors()->count())->toBe(0)
        ->and($edition->contributors()->count())->toBe(0);
});

it('searches literal parent title wildcards without querying for works', function (): void {
    $literal = Reference::create(['type' => ReferenceType::Book, 'title' => '100%_literal']);
    Reference::create(['type' => ReferenceType::Book, 'title' => '100XXliteral']);

    expect(ReferenceForm::searchParents('edition', '%_'))->toBe([$literal->id => $literal->title])
        ->and(ReferenceForm::searchParents(ReferenceRecordKind::Edition, '%_'))->toBe([$literal->id => $literal->title])
        ->and(ReferenceForm::parentLabel('part', $literal->id))->toBe($literal->title)
        ->and(ReferenceForm::parentLabel(ReferenceRecordKind::Part, $literal->id))->toBe($literal->title);

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        expect(ReferenceForm::searchParents('work', '%'))->toBe([])
            ->and(ReferenceForm::parentLabel('work', $literal->id))->toBeNull()
            ->and(ReferenceForm::searchParents(ReferenceRecordKind::Work, '%'))->toBe([])
            ->and(ReferenceForm::parentLabel(ReferenceRecordKind::Work, $literal->id))->toBeNull()
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('reports domain hierarchy failures on the edit form', function (): void {
    $work = Reference::create(['type' => ReferenceType::Book, 'title' => 'Root work']);
    $parent = Reference::create(['type' => ReferenceType::Book, 'title' => 'Other work']);
    Reference::create([
        'type' => ReferenceType::Book,
        'title' => 'Existing edition',
        'record_kind' => ReferenceRecordKind::Edition,
        'parent_id' => $work->id,
    ]);

    Livewire::test(EditReference::class, ['record' => $work->getRouteKey()])
        ->fillForm(['record_kind' => 'edition'])
        ->fillForm(['parent_id' => $parent->id])
        ->call('save')
        ->assertHasFormErrors(['record_kind']);

    expect($work->refresh()->record_kind)->toBe(ReferenceRecordKind::Work);
});

it('rejects non HTTP URLs through the form and prefixes domain errors', function (): void {
    Livewire::test(CreateReference::class)
        ->fillForm(['title' => 'Bad URL', 'type' => 'book', 'record_kind' => 'work', 'url' => 'ftp://example.com'])
        ->call('create')
        ->assertHasFormErrors(['url']);

    $exception = FormValidation::forData(ValidationException::withMessages([
        'parent_id' => 'Invalid parent',
        'data.url' => 'Invalid URL',
        'status' => 'Reload before saving',
    ]));

    expect($exception->errors())->toHaveKeys(['data.parent_id', 'data.url', 'data.status'])
        ->not->toHaveKey('data.data.url');
});

it('mounts media fields with bounded upload settings on the references disk', function (): void {
    config()->set('filament-references.features.media', true);
    config()->set('filament-references.features.media_max_size_kb', 2048);
    config()->set('filament-references.features.gallery_max_files', 8);
    config()->set('references.media.disk', 'local');

    $page = Livewire::test(CreateReference::class)->assertOk();
    $fields = [];

    foreach ($page->instance()->form->getComponents() as $section) {
        foreach ($section->getChildComponents() as $component) {
            if ($component instanceof SpatieMediaLibraryFileUpload) {
                $fields[$component->getName()] = $component;
            }
        }
    }

    expect($fields)->toHaveKeys(['front_cover', 'back_cover', 'gallery']);

    foreach ($fields as $field) {
        expect($field->getDiskName())->toBe('local')
            ->and($field->getMaxSize())->toBe(2048);
    }

    expect($fields['gallery']->getMaxFiles())->toBe(8);

    $reference = Reference::create(['type' => ReferenceType::Book, 'title' => 'Media work']);
    Livewire::test(ViewReference::class, ['record' => $reference->getRouteKey()])->assertOk();
});

it('reuses loaded work contributor identities without additional queries', function (): void {
    $work = Reference::create(['type' => ReferenceType::Book, 'title' => 'Authored work']);
    $contributor = User::factory()->create();
    $type = $contributor->getMorphClass();
    config()->set('filament-references.features.contributor_types', [$type => 'People']);
    app(ManageReferenceContributors::class)->sync($work, ['role' => 'author', 'type' => $type, 'ids' => [$contributor->getKey()]]);
    $work->load('contributors');

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        expect(ReferenceInfolist::effectiveAuthorIdentities($work))->toBe(['People: ' . $contributor->getKey()])
            ->and(ReferenceInfolist::effectiveAuthorIdentities($work))->toBe(['People: ' . $contributor->getKey()])
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(ReferencePresentation::label(ReferencePartType::class, 'chapter'))->toBe(ReferencePartType::Chapter->label())
        ->and(ReferencePresentation::statusColor(ReferenceStatus::Published))->toBe('success');
});
