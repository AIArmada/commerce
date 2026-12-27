<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\CredentialType;
use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Enums\PersonStatus;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Affiliations\Actions\SaveAffiliation;
use AIArmada\Persons\Features\Affiliations\Actions\SyncPersonAffiliationsAction;
use AIArmada\Persons\Features\Affiliations\Api\AffiliationSubjectValidator;
use AIArmada\Persons\Features\Affiliations\Data\AffiliationPatchData;
use AIArmada\Persons\Features\Affiliations\Data\InstitutionAffiliationData;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Affiliations\Models\AffiliationRole;
use AIArmada\Persons\Features\Credentials\Actions\AssignCredentialAction;
use AIArmada\Persons\Features\Credentials\Actions\DeleteCredentialDefinition;
use AIArmada\Persons\Features\Credentials\Models\CredentialAssignment;
use AIArmada\Persons\Features\Credentials\Models\CredentialDefinition;
use AIArmada\Persons\Features\Identity\Actions\CreatePersonAction;
use AIArmada\Persons\Features\Identity\Actions\DeletePersonAction;
use AIArmada\Persons\Features\Identity\Actions\ReorderFeaturedPersonsAction;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use AIArmada\Persons\Features\Identity\Actions\SyncPersonNamesAction;
use AIArmada\Persons\Features\Identity\Data\PersonNameData;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Features\Titles\Actions\AssignTitleAction;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitle;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitleIssuer;
use AIArmada\Persons\Features\Titles\Actions\ReorderTitleAction;
use AIArmada\Persons\Features\Titles\Actions\SyncPersonTitleAssignmentsAction;
use AIArmada\Persons\Features\Titles\Data\TitleAssignmentData;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use AIArmada\Persons\Features\Titles\Models\TitleIssuer;
use AIArmada\Persons\Models\Person;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    persons_register_morph_map('person');
});

describe('person integrity guards', function (): void {
    it('rejects missing or blank names in CreatePersonAction', function (): void {
        expect(fn () => app(CreatePersonAction::class)->execute([]))
            ->toThrow(InvalidArgumentException::class, 'name is required');

        expect(fn () => app(CreatePersonAction::class)->execute(['name' => '   ']))
            ->toThrow(InvalidArgumentException::class, 'name is required');

        expect(fn () => app(CreatePersonAction::class)->execute(['name' => str_repeat('a', 256)]))
            ->toThrow(InvalidArgumentException::class, '255');

        expect(fn () => app(CreatePersonAction::class)->execute(['name' => 'Valid', 'status' => 'bogus']))
            ->toThrow(InvalidArgumentException::class, 'status');
    });

    it('creates a person through the validated action', function (): void {
        $person = app(CreatePersonAction::class)->execute([
            'name' => 'Action Created',
            'status' => PersonStatus::Published,
        ]);

        expect($person->exists)->toBeTrue()
            ->and($person->slug)->toStartWith('action-created-')
            ->and($person->published_at)->not->toBeNull();
    });

    it('eager-loads the formatted-name graph without N+1', function (): void {
        $person = Person::create(['name' => 'Titled Person']);
        $category = TitleCategory::create(['code' => 'honour', 'name' => 'Honour', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Datuk',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        TitleAssignment::create([
            'titleable_type' => 'person',
            'titleable_id' => $person->id,
            'title_id' => $title->id,
            'status' => AssignmentStatus::Active,
        ]);

        $revoked = Title::create([
            'category_id' => $category->id,
            'name' => 'Former',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 2,
        ]);
        app(AssignTitleAction::class)->execute($person, $revoked->id, ['status' => AssignmentStatus::Revoked]);

        $loaded = Person::withFormattedName()->findOrFail($person->id);

        expect($loaded->relationLoaded('titleAssignments'))->toBeTrue()
            ->and($loaded->titleAssignments)->toHaveCount(2);

        DB::enableQueryLog();
        $name = $loaded->formatted_name;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($name)->toBe('Datuk Titled Person')
            ->and($queries)->toBeEmpty();
    });

    it('returns the existing assignment instead of duplicating', function (): void {
        $person = Person::create(['name' => 'Double Assign']);
        $category = TitleCategory::create(['code' => 'academic', 'name' => 'Academic', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);

        $first = app(AssignTitleAction::class)->execute($person, $title->id);
        $second = app(AssignTitleAction::class)->execute($person, $title->id);

        expect($second->id)->toBe($first->id)
            ->and(TitleAssignment::count())->toBe(1);

        expect(fn () => DB::table($first->getTable())->insert([
            'id' => (string) Str::uuid(),
            'titleable_type' => 'person',
            'titleable_id' => $person->id,
            'title_id' => $title->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects unknown or invalid assignment attributes', function (): void {
        $person = Person::create(['name' => 'Attr Guard']);
        $category = TitleCategory::create(['code' => 'academic', 'name' => 'Academic', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);

        expect(fn () => app(AssignTitleAction::class)->execute($person, $title->id, ['title_id' => 'x']))
            ->toThrow(InvalidArgumentException::class, 'Unknown');

        expect(fn () => app(AssignTitleAction::class)->execute($person, $title->id, ['status' => 'bogus']))
            ->toThrow(InvalidArgumentException::class, 'status');

        $credential = CredentialDefinition::create([
            'name' => 'CPA',
            'credential_type' => CredentialType::ProfessionalLicense,
        ]);

        expect(fn () => app(AssignCredentialAction::class)->execute($person, $credential->id, ['status' => 'bogus']))
            ->toThrow(InvalidArgumentException::class, 'status');
    });

    it('deletes a person with all children atomically', function (): void {
        $person = Person::create(['name' => 'Cascade Delete']);
        app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'Cascade Delete',
            'language_code' => 'en',
            'is_primary' => false,
        ]);
        $category = TitleCategory::create(['code' => 'honour', 'name' => 'Honour', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Datuk',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        app(AssignTitleAction::class)->execute($person, $title->id);

        expect(app(DeletePersonAction::class)->execute($person))->toBeTrue();

        expect(Person::query()->whereKey($person->id)->exists())->toBeFalse()
            ->and(PersonName::query()->where('person_id', $person->id)->exists())->toBeFalse()
            ->and(TitleAssignment::query()->where('titleable_id', $person->id)->exists())->toBeFalse();
    });

    it('rolls back deletion when a dependent record cannot be deleted', function (): void {
        $person = Person::create(['name' => 'Deletion Veto']);
        $name = app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'Deletion Veto',
            'language_code' => 'en',
            'is_primary' => false,
        ]);
        $category = TitleCategory::create(['code' => 'veto', 'name' => 'Veto', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $assignment = app(AssignTitleAction::class)->execute($person, $title->id);

        TitleAssignment::deleting(static fn (TitleAssignment $record): bool => $record->id !== $assignment->id);

        expect(fn () => app(DeletePersonAction::class)->execute($person))
            ->toThrow(RuntimeException::class, 'Person dependent deletion was cancelled.');

        expect(Person::query()->whereKey($person->id)->exists())->toBeTrue()
            ->and(PersonName::query()->whereKey($name->id)->exists())->toBeTrue()
            ->and(TitleAssignment::query()->whereKey($assignment->id)->exists())->toBeTrue();
    });

    it('keeps derived identity fields out of mass assignment', function (): void {
        $person = Person::create([
            'name' => 'Derived Guard',
            'searchable_name' => 'forged searchable',
            'published_at' => '2026-01-01 00:00:00',
        ]);

        expect($person->searchable_name)->toBe('derived guard')
            ->and($person->published_at)->toBeNull();
    });

    it('skips existence re-checks when assignment references are unchanged', function (): void {
        $person = Person::create(['name' => 'Dirty Guard']);
        $category = TitleCategory::create(['code' => 'honour', 'name' => 'Honour', 'sort_order' => 1]);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Datuk',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $assignment = app(AssignTitleAction::class)->execute($person, $title->id);

        $assignment->status = AssignmentStatus::Revoked;

        DB::enableQueryLog();
        $assignment->save();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $selects = array_filter($queries, static fn (array $query): bool => str_starts_with(mb_strtolower($query['query']), 'select'));

        expect($selects)->toBeEmpty();
    });
});

it('rolls back title deletion when the parent deletion is cancelled', function (): void {
    $person = Person::create(['name' => 'Title Deletion Veto']);
    $category = TitleCategory::create(['code' => 'title-veto', 'name' => 'Title Veto', 'sort_order' => 1]);
    $title = Title::create([
        'category_id' => $category->id,
        'name' => 'Dr.',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $assignment = app(AssignTitleAction::class)->execute($person, $title->id);

    Title::deleting(static fn (Title $record): bool => $record->id !== $title->id);

    expect(fn () => app(DeleteTitle::class)->execute($title))
        ->toThrow(RuntimeException::class, 'Title deletion was cancelled.');

    expect(Title::query()->whereKey($title->id)->exists())->toBeTrue()
        ->and(TitleAssignment::query()->whereKey($assignment->id)->exists())->toBeTrue();
});

it('rolls back credential definition deletion when an assignment vetoes deletion', function (): void {
    $person = Person::create(['name' => 'Credential Deletion Veto']);
    $definition = CredentialDefinition::create([
        'name' => 'CPA',
        'credential_type' => CredentialType::ProfessionalLicense,
    ]);
    $assignment = app(AssignCredentialAction::class)->execute($person, $definition->id);

    CredentialAssignment::deleting(static fn (CredentialAssignment $record): bool => $record->id !== $assignment->id);

    expect(fn () => app(DeleteCredentialDefinition::class)->execute($definition))
        ->toThrow(RuntimeException::class, 'CredentialDefinition assignment deletion was cancelled.');

    expect(CredentialDefinition::query()->whereKey($definition->id)->exists())->toBeTrue()
        ->and(CredentialAssignment::query()->whereKey($assignment->id)->exists())->toBeTrue();
});

it('rejects updates and deletes of another person title assignment', function (): void {
    $person = Person::create(['name' => 'Title Owner']);
    $other = Person::create(['name' => 'Other Person']);
    $category = TitleCategory::create(['code' => 'assignment-guard', 'name' => 'Assignment Guard', 'sort_order' => 1]);
    $title = Title::create([
        'category_id' => $category->id,
        'name' => 'Dr.',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $action = app(AssignTitleAction::class);
    $assignment = $action->execute($person, $title->id);

    expect(fn () => $action->update($other, $assignment, ['status' => 'revoked']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $action->delete($other, $assignment))
        ->toThrow(AuthorizationException::class);

    expect($action->update($person, $assignment, ['status' => 'revoked'])->status)->toBe(AssignmentStatus::Revoked);
    expect($action->delete($person, $assignment))->toBeTrue();
});

it('rejects invalid credential dates and cross-person assignment writes', function (): void {
    $person = Person::create(['name' => 'Credential Owner']);
    $other = Person::create(['name' => 'Other Credential Person']);
    $definition = CredentialDefinition::create([
        'name' => 'CPA',
        'credential_type' => CredentialType::ProfessionalLicense,
    ]);
    $action = app(AssignCredentialAction::class);

    expect(fn () => $action->execute($person, $definition->id, [
        'date_obtained' => '2026-01-02',
        'date_expired' => '2026-01-01',
    ]))->toThrow(InvalidArgumentException::class, 'The expiry date');

    $assignment = $action->execute($person, $definition->id);
    $otherDefinition = CredentialDefinition::create([
        'name' => 'Other licence',
        'credential_type' => CredentialType::ProfessionalLicense,
    ]);
    $action->execute($person, $otherDefinition->id);

    expect(fn () => $action->update($person, $assignment, ['credential_id' => $otherDefinition->id]))
        ->toThrow(InvalidArgumentException::class, 'already');

    expect(fn () => $action->update($other, $assignment, ['status' => 'revoked']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $action->delete($other, $assignment))
        ->toThrow(AuthorizationException::class);

    expect($action->update($person, $assignment, ['status' => 'revoked'])->status)->toBe(AssignmentStatus::Revoked);
    expect($action->delete($person, $assignment))->toBeTrue();
});

it('preserves the current title order when updating an outdated record without an ordering change', function (): void {
    $category = TitleCategory::create(['code' => 'stale-order', 'name' => 'Stale Order', 'sort_order' => 1]);
    $action = app(ReorderTitleAction::class);
    $first = $action->create([
        'category_id' => $category->id,
        'name' => 'First',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $stale = $first->fresh();
    $second = $action->create([
        'category_id' => $category->id,
        'name' => 'Second',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);

    $updated = $action->update($stale, ['name' => 'Renamed']);

    expect($updated->name)->toBe('Renamed')
        ->and($updated->sort_order)->toBe(2)
        ->and($second->fresh()->sort_order)->toBe(1);
});

it('rejects a title update when its category has changed since it was loaded', function (): void {
    $source = TitleCategory::create(['code' => 'source-order', 'name' => 'Source', 'sort_order' => 1]);
    $target = TitleCategory::create(['code' => 'target-order', 'name' => 'Target', 'sort_order' => 2]);
    $action = app(ReorderTitleAction::class);
    $title = $action->create([
        'category_id' => $source->id,
        'name' => 'Movable',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $stale = $title->fresh();
    $action->update($title, ['category_id' => $target->id]);

    expect(fn () => $action->update($stale, ['name' => 'Outdated']))
        ->toThrow(ValidationException::class);

    expect($title->fresh()->category_id)->toBe($target->id)
        ->and($title->fresh()->name)->toBe('Movable');
});

it('rejects ordering a title in a missing category', function (): void {
    expect(fn () => app(ReorderTitleAction::class)->create([
        'category_id' => (string) Str::uuid(),
        'name' => 'Orphan',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]))->toThrow(ValidationException::class);

    expect(Title::query()->where('name', 'Orphan')->exists())->toBeFalse();
});

it('nulls title assignment issuer ids when a title issuer is deleted', function (): void {
    $issuer = TitleIssuer::create([
        'issuer_name' => 'Professional Board',
        'issuer_type' => 'professional_board',
    ]);
    $category = TitleCategory::create(['code' => 'issuer-delete', 'name' => 'Issuer Delete', 'sort_order' => 1]);
    $title = Title::create([
        'category_id' => $category->id,
        'name' => 'Certified',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $person = Person::create(['name' => 'Issuer Assignment']);
    $assignment = TitleAssignment::create([
        'titleable_type' => 'person',
        'titleable_id' => $person->id,
        'title_id' => $title->id,
        'issuer_id' => $issuer->id,
        'status' => AssignmentStatus::Active,
    ]);

    expect(app(DeleteTitleIssuer::class)->execute($issuer))->toBeTrue()
        ->and(TitleIssuer::query()->whereKey($issuer->id)->exists())->toBeFalse()
        ->and($assignment->fresh()?->issuer_id)->toBeNull();
});

it('rejects malformed title categories without querying UUID columns', function (): void {
    expect(fn () => app(ReorderTitleAction::class)->create([
        'category_id' => 'not-a-uuid',
        'name' => 'Invalid category',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]))->toThrow(ValidationException::class);
});

it('rejects non-string title categories and malformed featured order payloads', function (): void {
    expect(fn () => app(ReorderTitleAction::class)->create([
        'category_id' => ['invalid'],
        'name' => 'Invalid category shape',
        'usage_position' => TitleUsagePosition::BeforeName,
    ]))->toThrow(ValidationException::class)
        ->and(fn () => app(ReorderFeaturedPersonsAction::class)->handle(Person::class, [['invalid']]))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(ReorderFeaturedPersonsAction::class)->handle(Person::class, ['invalid-uuid']))
        ->toThrow(ValidationException::class);
});

it('rejects assignment creation against a deleted polymorphic target', function (): void {
    $person = Person::create(['name' => 'Deleted Target']);
    $stale = $person->fresh();
    $category = TitleCategory::create(['code' => 'deleted-target', 'name' => 'Deleted Target', 'sort_order' => 1]);
    $title = Title::create([
        'category_id' => $category->id,
        'name' => 'Dr.',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $credential = CredentialDefinition::create([
        'name' => 'CPA',
        'credential_type' => CredentialType::ProfessionalLicense,
    ]);

    app(DeletePersonAction::class)->execute($person);

    expect(fn () => app(AssignTitleAction::class)->execute($stale, $title->id))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(AssignCredentialAction::class)->execute($stale, $credential->id))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(SaveAffiliation::class)->create($stale, []))
        ->toThrow(ModelNotFoundException::class);

    expect(TitleAssignment::query()->count())->toBe(0)
        ->and(CredentialAssignment::query()->count())->toBe(0)
        ->and(Affiliation::query()->count())->toBe(0);
});

it('rejects malformed assignment reference and status shapes before querying UUID columns', function (): void {
    $person = Person::create(['name' => 'Malformed Assignment']);
    $id = (string) Str::uuid();

    expect(fn () => app(AssignTitleAction::class)->execute($person, 'invalid-uuid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AssignCredentialAction::class)->execute($person, 'invalid-uuid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AssignTitleAction::class)->execute($person, $id, ['status' => ['invalid']]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AssignCredentialAction::class)->execute($person, $id, ['status' => ['invalid']]))
        ->toThrow(InvalidArgumentException::class);
});

it('synchronizes titles atomically while retaining selected assignment identities and metadata', function (): void {
    $person = Person::factory()->create();
    $other = Person::factory()->create();
    $category = TitleCategory::create(['code' => 'sync-titles', 'name' => 'Sync titles']);
    $titles = [];

    foreach (['First', 'Second', 'Third'] as $index => $name) {
        $titles[] = Title::create([
            'category_id' => $category->id,
            'name' => $name,
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => $index + 1,
        ]);
    }

    [$first, $second, $third] = $titles;
    $assign = app(AssignTitleAction::class);
    $sync = app(SyncPersonTitleAssignmentsAction::class);
    $original = $assign->execute($person, $first->id, ['date_awarded' => '2020-01-01', 'status' => AssignmentStatus::Revoked]);
    $foreign = $assign->execute($other, $third->id);

    $sync->handleIds($person, [mb_strtoupper($first->id), $second->id, $first->id]);

    expect($original->fresh()->status)->toBe(AssignmentStatus::Revoked)
        ->and($original->fresh()->date_awarded?->toDateString())->toBe('2020-01-01')
        ->and($person->titleAssignments()->count())->toBe(2);

    expect(fn () => $sync->handle($person, [new TitleAssignmentData($third->id, $foreign->id)]))
        ->toThrow(InvalidArgumentException::class, 'does not belong')
        ->and($person->titleAssignments()->count())->toBe(2);

    expect(fn () => $assign->update($person, $original, ['title_id' => $second->id]))
        ->toThrow(InvalidArgumentException::class, 'already');

    $sync->handle($person, [new TitleAssignmentData(mb_strtoupper($first->id), mb_strtoupper($original->id), dateAwarded: '2021-01-01')]);

    expect($original->fresh()->date_awarded?->toDateString())->toBe('2021-01-01')
        ->and($person->titleAssignments()->count())->toBe(1)
        ->and($foreign->fresh())->not->toBeNull();

    $sync->handle($person, [new TitleAssignmentData(mb_strtoupper($first->id), dateAwarded: '2021-01-01')]);

    expect($original->fresh())->not->toBeNull()
        ->and($person->titleAssignments()->count())->toBe(1);

    $assign->execute($person, $second->id);
    $sync->handle($person, [new TitleAssignmentData($second->id, $original->id)]);
    expect($person->titleAssignments()->sole()->id)->toBe($original->id)
        ->and($original->fresh()->title_id)->toBe($second->id);
});

it('rolls back a title synchronization when a later assignment save is vetoed', function (): void {
    $person = Person::factory()->create();
    $category = TitleCategory::create(['code' => 'sync-veto', 'name' => 'Sync veto']);
    $first = Title::create(['category_id' => $category->id, 'name' => 'First', 'usage_position' => TitleUsagePosition::BeforeName]);
    $second = Title::create(['category_id' => $category->id, 'name' => 'Second', 'usage_position' => TitleUsagePosition::BeforeName, 'sort_order' => 1]);
    $original = app(AssignTitleAction::class)->execute($person, $first->id);

    TitleAssignment::creating(static fn (TitleAssignment $assignment): bool => $assignment->title_id !== $second->id);

    expect(fn () => app(SyncPersonTitleAssignmentsAction::class)->handle($person, [new TitleAssignmentData($second->id)]))
        ->toThrow(RuntimeException::class, 'cancelled')
        ->and($original->fresh())->not->toBeNull()
        ->and($person->titleAssignments()->count())->toBe(1);
});

it('synchronizes names with an explicit locale and preserves other persons and primary groups', function (): void {
    $person = Person::factory()->create();
    $other = Person::factory()->create();
    $sync = app(SyncPersonNamesAction::class);
    $name = $sync->save($person, new PersonNameData(nameType: PersonNameType::Display, fullName: 'Original', isPrimary: true), 'ms');
    $foreign = $sync->save($other, new PersonNameData(nameType: PersonNameType::Display, fullName: 'Other'), 'ar');

    expect(fn () => $sync->handle($person, [new PersonNameData($foreign->id, PersonNameType::Display, 'Foreign')], 'ms'))
        ->toThrow(InvalidArgumentException::class, 'does not belong')
        ->and($name->fresh()->full_name)->toBe('Original');

    $sync->handle($person, [
        new PersonNameData(mb_strtoupper($name->id), PersonNameType::Display, 'Edited', isPrimary: true),
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'Arabic', languageCode: 'ar', isPrimary: true),
    ], 'ms');

    expect($name->fresh()->full_name)->toBe('Edited')
        ->and($name->fresh()->language_code)->toBe('ms')
        ->and($person->names()->where('is_primary', true)->count())->toBe(2);

    $sync->save($person, new PersonNameData($name->id, fullName: 'Patched'), 'en');

    expect($name->fresh()->language_code)->toBe('ms')
        ->and($sync->delete($person, [$name->id, $foreign->id]))->toBe(1)
        ->and($foreign->fresh())->not->toBeNull();
});

it('rolls back earlier name changes when a later replacement is vetoed', function (): void {
    $person = Person::factory()->create();
    $sync = app(SyncPersonNamesAction::class);
    $name = $sync->save($person, new PersonNameData(nameType: PersonNameType::Display, fullName: 'Original'), 'ms');

    PersonName::creating(static fn (PersonName $record): bool => $record->full_name !== 'Rejected');

    expect(fn () => $sync->handle($person, [
        new PersonNameData($name->id, PersonNameType::Display, 'Edited'),
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'Rejected'),
    ], 'ms'))->toThrow(RuntimeException::class, 'cancelled')
        ->and($name->fresh()->full_name)->toBe('Original')
        ->and($person->names()->count())->toBe(1);
});

it('synchronizes institution affiliations through guarded writers and cleans removed roles', function (): void {
    config(['persons.models.institution' => Person::class]);

    $person = Person::factory()->create();
    $first = Person::factory()->create();
    $second = Person::factory()->create();
    $sync = app(SyncPersonAffiliationsAction::class);
    $validator = new class implements AffiliationSubjectValidator
    {
        public function assertValid(string $subjectType, string $subjectId, array $institutionIds): void
        {
            if (Person::query()->whereKey($institutionIds)->count() !== count($institutionIds)) {
                throw new InvalidArgumentException('Unknown institution.');
            }
        }
    };

    $original = $sync->attach($person, $first->id, new AffiliationPatchData(AffiliationType::Employee, 'Original', '2020-01-01', isPrimary: true), $validator);
    $role = AffiliationRole::query()->create(['affiliation_id' => $original->id, 'role_name' => 'Lecturer']);

    expect(fn () => $sync->handle($person, [new InstitutionAffiliationData((string) Str::uuid(), AffiliationType::Member, null, true)], $validator))
        ->toThrow(InvalidArgumentException::class, 'Unknown institution')
        ->and($original->fresh()->is_primary)->toBeTrue();

    $sync->handle($person, [
        new InstitutionAffiliationData(mb_strtoupper($first->id), AffiliationType::Member, 'Edited', false),
        new InstitutionAffiliationData($second->id, AffiliationType::Member, 'New', true),
    ], $validator);

    expect($original->fresh()->affiliation_type)->toBe(AffiliationType::Employee)
        ->and($original->fresh()->joined_at?->toDateString())->toBe('2020-01-01')
        ->and($original->fresh()->position)->toBe('Edited')
        ->and($original->fresh()->is_primary)->toBeFalse()
        ->and($role->fresh())->not->toBeNull();

    $sync->update($person, $original->id, new AffiliationPatchData(clearPosition: true, clearJoinedAt: true));

    expect($original->fresh()->position)->toBeNull()
        ->and($original->fresh()->joined_at)->toBeNull();

    expect($sync->detach($person, [$first->id]))->toBe(1)
        ->and($original->fresh())->toBeNull()
        ->and($role->fresh())->toBeNull()
        ->and(Affiliation::query()->where('affiliatable_id', $person->id)->where('is_primary', true)->sole()->institution_id)->toBe($second->id);
});

it('serializes competing title name and affiliation replacements in both orders', function (): void {
    config(['persons.models.institution' => Person::class]);

    ExtractionRaceDatabase::run('persons', function (ExtractionRaceDatabase $race): void {
        $person = Person::create(['name' => 'Concurrent Person']);
        $institution = Person::create(['name' => 'Concurrent Institution']);
        $category = TitleCategory::create(['code' => 'race', 'name' => 'Race']);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $target = fn (): Person => Person::query()->findOrFail($person->id);
        $validator = new class implements AffiliationSubjectValidator
        {
            public function assertValid(string $subjectType, string $subjectId, array $institutionIds): void
            {
                if (Person::query()->whereKey($institutionIds)->count() !== count($institutionIds)) {
                    throw new InvalidArgumentException('Unknown institution.');
                }
            }
        };

        $setTitles = fn () => app(SyncPersonTitleAssignmentsAction::class)->handleIds($target(), [$title->id]);
        $clearTitles = fn () => app(SyncPersonTitleAssignmentsAction::class)->handleIds($target(), []);
        $race->blocked($setTitles, $clearTitles);
        expect($target()->titleAssignments()->count())->toBe(1);
        $race->blocked($clearTitles, $setTitles);
        expect($target()->titleAssignments()->count())->toBe(0);
        $race->onSecond($setTitles);
        expect($target()->titleAssignments()->count())->toBe(1);

        $setNames = fn () => app(SyncPersonNamesAction::class)->handle($target(), [
            new PersonNameData(nameType: PersonNameType::Display, fullName: 'Concurrent Name', isPrimary: true),
        ], 'ms');
        $clearNames = fn () => app(SyncPersonNamesAction::class)->handle($target(), [], 'ms');
        $race->blocked($setNames, $clearNames);
        expect($target()->names()->count())->toBe(1);
        $race->blocked($clearNames, $setNames);
        expect($target()->names()->count())->toBe(0);
        $race->onSecond($setNames);
        expect($target()->names()->sole()->full_name)->toBe('Concurrent Name');

        $setAffiliations = fn () => app(SyncPersonAffiliationsAction::class)->handle($target(), [
            new InstitutionAffiliationData($institution->id, AffiliationType::Member, null, true),
        ], $validator);
        $clearAffiliations = fn () => app(SyncPersonAffiliationsAction::class)->handle($target(), [], $validator);
        $countAffiliations = fn (): int => Affiliation::query()->where('affiliatable_id', $person->id)->count();
        $race->blocked($setAffiliations, $clearAffiliations);
        expect($countAffiliations())->toBe(1);
        $race->blocked($clearAffiliations, $setAffiliations);
        expect($countAffiliations())->toBe(0);
        $race->onSecond($setAffiliations);
        expect($countAffiliations())->toBe(1);
    });
});

it('requires an affiliation type before creating or clearing an affiliation', function (): void {
    $person = Person::factory()->create();
    $writer = app(SaveAffiliation::class);
    expect(fn () => $writer->create($person, []))->toThrow(InvalidArgumentException::class);
    $record = $writer->create($person, ['affiliation_type' => AffiliationType::Member]);
    expect(fn () => $writer->update($person, $record, ['affiliation_type' => null]))->toThrow(InvalidArgumentException::class)
        ->and($record->fresh()->affiliation_type)->toBe(AffiliationType::Member);
});

it('serializes issuer deletion with assignment writes', function (): void {
    ExtractionRaceDatabase::run('persons', function (ExtractionRaceDatabase $race): void {
        $person = Person::factory()->create();
        $issuer = TitleIssuer::create(['issuer_name' => 'Board', 'issuer_type' => 'professional_board']);
        $category = TitleCategory::create(['code' => 'board', 'name' => 'Board']);
        $title = Title::create(['category_id' => $category->id, 'name' => 'Dr', 'usage_position' => TitleUsagePosition::BeforeName, 'sort_order' => 1]);
        $race->blocked(
            fn () => app(DeleteTitleIssuer::class)->execute($issuer),
            fn () => app(AssignTitleAction::class)->execute(Person::query()->findOrFail($person->id), $title->id, ['issuer_id' => $issuer->id]),
        );
        expect($person->titleAssignments()->count())->toBe(0);
    });
});
