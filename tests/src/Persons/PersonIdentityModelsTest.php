<?php

declare(strict_types=1);

use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\CredentialType;
use AIArmada\Persons\Enums\Gender;
use AIArmada\Persons\Enums\IssuerType;
use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Enums\PersonStatus;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Affiliations\Actions\SaveAffiliation;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Affiliations\Models\AffiliationRole;
use AIArmada\Persons\Features\Credentials\Actions\SaveCredentialDefinition;
use AIArmada\Persons\Features\Credentials\Models\CredentialAssignment;
use AIArmada\Persons\Features\Credentials\Models\CredentialDefinition;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use AIArmada\Persons\Features\Identity\Actions\SyncPersonNamesAction;
use AIArmada\Persons\Features\Identity\Data\PersonNameData;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Features\Titles\Actions\ReorderTitleAction;
use AIArmada\Persons\Features\Titles\Actions\SaveTitleIssuer;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use AIArmada\Persons\Features\Titles\Models\TitleIssuer;
use AIArmada\Persons\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    persons_register_morph_map('person');
});

describe('person identity models', function (): void {

    it('creates a person with basic fields', function (): void {
        $person = Person::create([
            'name' => 'Ahmad Rahman',
            'family_name' => 'Rahman',
            'middle_name' => 'Bin',
            'gender' => 'male',
            'status' => PersonStatus::Published,
        ]);

        expect($person->name)->toBe('Ahmad Rahman');
        expect($person->family_name)->toBe('Rahman');
        expect($person->middle_name)->toBe('Bin');
        expect($person->gender)->toBe(Gender::Male);
        expect($person->status)->toBe(PersonStatus::Published);
        expect($person->slug)->toBe('ahmad-rahman-' . mb_substr($person->getKey(), 0, 8));
        expect($person->searchable_name)->toContain('ahmad rahman');
    });

    it('suffixes an explicit slug when another person already uses it', function (): void {
        Person::create([
            'name' => 'First Slug',
            'slug' => 'shared-slug',
        ]);

        $second = Person::create([
            'name' => 'Second Slug',
            'slug' => 'shared-slug',
        ]);

        expect($second->slug)->toBe('shared-slug-2');
    });

    it('creates a person with multi-context names', function (): void {
        $person = Person::factory()->create();

        app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'Ahmad Rahman',
            'language_code' => 'en',
            'is_primary' => true,
        ]);

        app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Religious,
            'full_name' => 'أحمد بن عبد الرحمن',
            'language_code' => 'ar',
        ]);

        app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Nickname,
            'full_name' => 'Mat',
            'language_code' => 'ms',
        ]);

        expect($person->fresh()->names)->toHaveCount(3);
        expect($person->names->first()->name_type)->toBe(PersonNameType::Display);
        expect($person->names->last()->name_type)->toBe(PersonNameType::Nickname);
    });

    it('updates searchable names and rejects changes to names owned by another person', function (): void {
        $person = Person::factory()->create(['name' => 'Original']);
        $other = Person::factory()->create();
        $action = app(SavePersonName::class);

        $name = $action->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'Distinct Alias',
            'language_code' => 'en',
            'is_primary' => true,
            'person_id' => $other->id,
        ]);

        expect($name->person_id)->toBe($person->id)
            ->and($person->fresh()->searchable_name)->toContain('distinct alias');

        expect(fn () => $action->update($other, $name, ['full_name' => 'Forged']))
            ->toThrow(AuthorizationException::class);

        $action->update($person, $name, ['full_name' => 'Updated Alias']);

        expect($person->fresh()->searchable_name)->toContain('updated alias')
            ->not->toContain('distinct alias');

        expect($action->delete($person, $name))->toBeTrue()
            ->and($person->fresh()->searchable_name)->not->toContain('updated alias');
    });

    it('replaces the primary name only within its name type and language scope', function (): void {
        $person = Person::factory()->create();

        app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'First Name',
            'language_code' => 'en',
            'is_primary' => true,
        ]);

        $second = app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Display,
            'full_name' => 'Second Name',
            'language_code' => 'en',
            'is_primary' => true,
        ]);

        expect($person->fresh()->names()->where('is_primary', true)->pluck('id')->all())
            ->toBe([$second->getKey()]);

        $nickname = app(SavePersonName::class)->create($person, [
            'name_type' => PersonNameType::Nickname,
            'full_name' => 'Nickname',
            'language_code' => 'en',
            'is_primary' => true,
        ]);

        expect($person->fresh()->names()->where('is_primary', true)->pluck('id')->all())
            ->toEqualCanonicalizing([$second->getKey(), $nickname->getKey()]);
    });

    it('keeps only one primary affiliation per affiliatable model', function (): void {
        $person = Person::factory()->create();

        $first = app(SaveAffiliation::class)->create($person, [
            'affiliation_type' => AffiliationType::Member,
            'is_primary' => true,
        ]);

        $second = app(SaveAffiliation::class)->create($person, [
            'affiliation_type' => AffiliationType::Employee,
            'is_primary' => true,
        ]);

        expect($person->fresh()->affiliations()->where('is_primary', true)->pluck('id')->all())
            ->toBe([$second->getKey()]);
    });

    it('creates a title category with titles', function (): void {
        $category = TitleCategory::create([
            'code' => 'test_category',
            'name' => 'Test Category',
            'sort_order' => 10,
        ]);

        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Test Title',
            'short_form' => 'TT',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 10,
        ]);

        expect($category->titles)->toHaveCount(1);
        expect($title->category->code)->toBe('test_category');
        expect($title->usage_position)->toBe(TitleUsagePosition::BeforeName);
        expect($title->usage_position->value)->toBe('before_name');
    });

    it('shifts titles when a title is moved within its usage and category scope', function (): void {
        $category = TitleCategory::create(['code' => 'ordered', 'name' => 'Ordered']);
        $first = Title::create([
            'category_id' => $category->id,
            'name' => 'First',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $second = Title::create([
            'category_id' => $category->id,
            'name' => 'Second',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 2,
        ]);

        app(ReorderTitleAction::class)->update($second, ['sort_order' => 1]);

        expect($second->fresh()->sort_order)->toBe(1)
            ->and($first->fresh()->sort_order)->toBe(2);
    });

    it('keeps the same title position when editing without reordering', function (): void {
        $category = TitleCategory::create(['code' => 'stable-order', 'name' => 'Stable Order']);
        $action = app(ReorderTitleAction::class);

        $first = $action->create([
            'category_id' => $category->id,
            'name' => 'First',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $second = $action->create([
            'category_id' => $category->id,
            'name' => 'Second',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 2,
        ]);

        $action->update($first, ['name' => 'Edited']);

        expect($first->fresh()->name)->toBe('Edited')
            ->and($first->fresh()->sort_order)->toBe(1)
            ->and($second->fresh()->sort_order)->toBe(2);
    });

    it('inserts a new title into an occupied ordering scope', function (): void {
        $category = TitleCategory::create(['code' => 'insert-order', 'name' => 'Insert Order']);
        $action = app(ReorderTitleAction::class);
        $attributes = [
            'category_id' => $category->id,
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ];

        $first = $action->create([...$attributes, 'name' => 'First']);
        $second = $action->create([...$attributes, 'name' => 'Second']);

        expect($first->fresh()->sort_order)->toBe(2)
            ->and($second->fresh()->sort_order)->toBe(1);
    });

    it('keeps sort orders independent between categories and usage positions', function (): void {
        $firstCategory = TitleCategory::create(['code' => 'first', 'name' => 'First']);
        $secondCategory = TitleCategory::create(['code' => 'second', 'name' => 'Second']);

        $first = Title::create([
            'category_id' => $firstCategory->id,
            'name' => 'First',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $second = Title::create([
            'category_id' => $secondCategory->id,
            'name' => 'Second',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $afterName = Title::create([
            'category_id' => $firstCategory->id,
            'name' => 'After',
            'usage_position' => TitleUsagePosition::AfterName,
            'sort_order' => 1,
        ]);

        expect($first->sort_order)->toBe(1)
            ->and($second->sort_order)->toBe(1)
            ->and($afterName->sort_order)->toBe(1);
    });

    it('assigns a title to a person polymorphically', function (): void {
        $person = Person::factory()->create();
        $category = TitleCategory::create(['code' => 'state_honour', 'name' => 'State Honour']);
        $title = Title::create([
            'category_id' => $category->id,
            'name' => 'Datuk',
            'short_form' => 'Datuk',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 90,
        ]);

        $assignment = TitleAssignment::create([
            'titleable_type' => 'person',
            'titleable_id' => $person->id,
            'title_id' => $title->id,
            'status' => AssignmentStatus::Active,
        ]);

        expect($person->fresh()->titleAssignments)->toHaveCount(1);
        expect($assignment->title->name)->toBe('Datuk');
        expect($assignment->titleable->getKey())->toBe($person->getKey());
    });

    it('creates credential definition and assignment', function (): void {
        $person = Person::factory()->create();
        $definition = CredentialDefinition::create([
            'name' => 'Doctor of Philosophy',
            'short_form' => 'PhD',
            'credential_type' => CredentialType::AcademicDegree,
        ]);

        $assignment = CredentialAssignment::create([
            'credentialable_type' => 'person',
            'credentialable_id' => $person->id,
            'credential_id' => $definition->id,
            'date_obtained' => '2020-06-15',
        ]);

        expect($person->fresh()->credentialAssignments)->toHaveCount(1);
        expect($assignment->credential->short_form)->toBe('PhD');
    });

    it('creates affiliation with roles for a person', function (): void {
        $person = Person::factory()->create();

        $affiliation = app(SaveAffiliation::class)->create($person, [
            'institution_id' => null,
            'affiliation_type' => AffiliationType::Employee,
            'is_primary' => true,
        ]);

        AffiliationRole::create([
            'affiliation_id' => $affiliation->id,
            'role_name' => 'CEO',
            'is_current' => true,
        ]);

        AffiliationRole::create([
            'affiliation_id' => $affiliation->id,
            'role_name' => 'Board Member',
            'is_current' => true,
        ]);

        expect($person->fresh()->affiliations)->toHaveCount(1);
        expect($affiliation->fresh()->roles)->toHaveCount(2);
    });

    it('formats display name with ordered titles', function (): void {
        $person = Person::create(['name' => 'Ahmad Rahman', 'status' => PersonStatus::Published]);
        $academic = TitleCategory::create(['code' => 'academic', 'name' => 'Academic', 'sort_order' => 20]);
        $honour = TitleCategory::create(['code' => 'state_honour', 'name' => 'State Honour', 'sort_order' => 10]);

        $datuk = Title::create([
            'category_id' => $honour->id,
            'name' => 'Datuk',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 90,
        ]);

        $dr = Title::create([
            'category_id' => $academic->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 110,
        ]);

        $phd = Title::create([
            'category_id' => $academic->id,
            'name' => 'PhD',
            'usage_position' => TitleUsagePosition::AfterName,
            'sort_order' => 10,
        ]);

        TitleAssignment::create(['titleable_type' => 'person', 'titleable_id' => $person->id, 'title_id' => $datuk->id, 'status' => 'active']);
        TitleAssignment::create(['titleable_type' => 'person', 'titleable_id' => $person->id, 'title_id' => $dr->id, 'status' => 'active']);
        TitleAssignment::create(['titleable_type' => 'person', 'titleable_id' => $person->id, 'title_id' => $phd->id, 'status' => 'active']);

        expect($person->formatted_name)->toBe('Datuk Dr. Ahmad Rahman, PhD');
    });

    it('keeps formatted name access pure when title assignments are not eager loaded', function (): void {
        $person = Person::create(['name' => 'Pure Accessor']);

        expect($person->relationLoaded('titleAssignments'))->toBeFalse();

        expect($person->formatted_name)->toBe('Pure Accessor')
            ->and($person->relationLoaded('titleAssignments'))->toBeFalse();
    });

    it('orders titles by category before title within each name position', function (): void {
        $person = Person::create(['name' => 'Ahmad Rahman', 'status' => PersonStatus::Published]);
        $religious = TitleCategory::create(['code' => 'religious', 'name' => 'Religious', 'sort_order' => 10]);
        $academic = TitleCategory::create(['code' => 'academic', 'name' => 'Academic', 'sort_order' => 20]);
        $professional = TitleCategory::create(['code' => 'professional', 'name' => 'Professional', 'sort_order' => 30]);

        $religiousTitle = Title::create([
            'category_id' => $religious->id,
            'name' => 'Ustaz',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 999,
        ]);
        $academicTitle = Title::create([
            'category_id' => $academic->id,
            'name' => 'Dr.',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $professionalTitle = Title::create([
            'category_id' => $professional->id,
            'name' => 'Ir.',
            'usage_position' => TitleUsagePosition::AfterName,
            'sort_order' => 999,
        ]);
        $academicPostNominal = Title::create([
            'category_id' => $academic->id,
            'name' => 'PhD',
            'usage_position' => TitleUsagePosition::AfterName,
            'sort_order' => 1,
        ]);

        foreach ([$religiousTitle, $academicTitle, $professionalTitle, $academicPostNominal] as $title) {
            TitleAssignment::create([
                'titleable_type' => 'person',
                'titleable_id' => $person->id,
                'title_id' => $title->id,
                'status' => AssignmentStatus::Active,
            ]);
        }

        expect($person->formatted_name)->toBe('Ustaz Dr. Ahmad Rahman, PhD, Ir.');
    });

    it('centralizes the published timestamp in person status transitions', function (): void {
        $publishedAt = CarbonImmutable::parse('2026-09-08 12:00:00');
        $person = Person::create(['name' => 'Status Transition']);

        $person->transitionStatus(PersonStatus::Published, $publishedAt);
        $person->save();

        expect($person->fresh()?->status)->toBe(PersonStatus::Published)
            ->and($person->fresh()?->published_at?->equalTo($publishedAt))->toBeTrue();

        $person->transitionStatus(PersonStatus::Archived, $publishedAt->addDay());
        $person->save();

        expect($person->fresh()?->status)->toBe(PersonStatus::Archived)
            ->and($person->fresh()?->published_at)->toBeNull();
    });

    it('rejects invalid biography shapes', function (): void {
        expect(fn (): Person => Person::create([
            'name' => 'Invalid Biography',
            'bio' => ['en' => ['not', 'text']],
        ]))->toThrow(InvalidArgumentException::class);
    });

    it('creates a title issuer', function (): void {
        $issuer = TitleIssuer::create([
            'issuer_name' => 'Board of Engineers Malaysia',
            'issuer_type' => IssuerType::ProfessionalBoard,
        ]);

        expect($issuer->issuer_name)->toBe('Board of Engineers Malaysia');
        expect($issuer->issuer_type)->toBe(IssuerType::ProfessionalBoard);
    });

    it('requires an institution for government and university title issuers', function (): void {
        expect(fn (): TitleIssuer => TitleIssuer::create([
            'issuer_name' => 'Government Board',
            'issuer_type' => IssuerType::Government,
        ]))->toThrow(InvalidArgumentException::class);
    });

    it('has no soft deletes or FK constraints in migrations', function (): void {
        $dir = __DIR__ . '/../../../packages/persons/database/migrations/';
        $files = glob($dir . '*.php');
        expect($files)->not->toBeEmpty();

        foreach ($files as $file) {
            $content = file_get_contents($file);

            expect($content)->not->toContain('softDeletes')
                ->and($content)->not->toContain('softDeletesTz')
                ->and($content)->not->toContain("foreign('")
                ->and($content)->not->toContain('constrained(');
        }
    });

    it('has uuid primary keys in all migrated person tables', function (): void {
        $tables = ['persons', 'person_names', 'title_categories', 'titles', 'title_issuers', 'title_assignments', 'credential_definitions', 'credential_assignments', 'affiliations', 'affiliation_roles'];

        foreach ($tables as $table) {
            $id = collect(Schema::getColumns($table))->firstWhere('name', 'id');
            $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);

            expect($id['type_name'] ?? null)->toBe('uuid')
                ->and($primary['columns'] ?? null)->toBe(['id']);
        }
    });

});

it('rejects cross-person affiliation changes and preserves existing primary on invalid replacement', function (): void {
    $person = Person::factory()->create();
    $other = Person::factory()->create();
    $action = app(SaveAffiliation::class);
    $record = $action->create($person, ['affiliation_type' => AffiliationType::Member, 'is_primary' => true]);

    expect(fn () => $action->update($other, $record, ['position' => 'Forged']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $action->delete($other, $record))->toThrow(AuthorizationException::class);
    expect($record->fresh()->is_primary)->toBeTrue();
});

it('preserves the existing primary affiliation when a replacement is vetoed', function (): void {
    $person = Person::factory()->create();
    $action = app(SaveAffiliation::class);
    $first = $action->create($person, ['affiliation_type' => AffiliationType::Member, 'is_primary' => true]);

    Affiliation::saving(static fn (Affiliation $record): bool => $record->affiliation_type !== AffiliationType::Employee);

    expect(fn () => $action->create($person, ['affiliation_type' => AffiliationType::Employee, 'is_primary' => true]))
        ->toThrow(RuntimeException::class, 'Affiliation persistence was cancelled.');

    expect($first->fresh()->is_primary)->toBeTrue()
        ->and($person->affiliations()->count())->toBe(1);
});

it('preserves affiliation roles when deletion is vetoed', function (): void {
    $person = Person::factory()->create();
    $action = app(SaveAffiliation::class);
    $record = $action->create($person, ['affiliation_type' => AffiliationType::Member]);
    $role = AffiliationRole::create(['affiliation_id' => $record->id, 'role_name' => 'Member', 'is_current' => true]);

    Affiliation::deleting(static fn (Affiliation $item): bool => $item->id !== $record->id);

    expect(fn () => $action->delete($person, $record))
        ->toThrow(RuntimeException::class, 'Affiliation deletion was cancelled.');

    expect(Affiliation::query()->whereKey($record->id)->exists())->toBeTrue()
        ->and(AffiliationRole::query()->whereKey($role->id)->exists())->toBeTrue();
});

it('rolls back title ordering when a title save is vetoed', function (): void {
    $category = TitleCategory::create(['code' => 'veto-order', 'name' => 'Veto Order']);
    $action = app(ReorderTitleAction::class);
    $first = $action->create([
        'category_id' => $category->id,
        'name' => 'First',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $second = $action->create([
        'category_id' => $category->id,
        'name' => 'Second',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 2,
    ]);

    Title::saving(static fn (Title $record): bool => $record->name !== 'Veto');

    expect(fn () => $action->create([
        'category_id' => $category->id,
        'name' => 'Veto',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]))->toThrow(RuntimeException::class, 'Title persistence was cancelled.');

    expect(fn () => $action->update($second, ['name' => 'Veto', 'sort_order' => 1]))
        ->toThrow(RuntimeException::class, 'Title persistence was cancelled.');

    expect($first->fresh()->sort_order)->toBe(1)
        ->and($second->fresh()->sort_order)->toBe(2)
        ->and($second->fresh()->name)->toBe('Second')
        ->and($category->titles()->count())->toBe(2);
});

it('rejects vetoed title issuer and credential definition persistence', function (): void {
    $issuer = app(SaveTitleIssuer::class);
    $definition = app(SaveCredentialDefinition::class);
    $savedIssuer = $issuer->create(['issuer_name' => 'Board', 'issuer_type' => IssuerType::ProfessionalBoard]);
    $savedDefinition = $definition->create(['name' => 'CPA', 'credential_type' => CredentialType::ProfessionalLicense]);

    TitleIssuer::saving(static fn (TitleIssuer $record): bool => $record->issuer_name !== 'Veto');
    CredentialDefinition::saving(static fn (CredentialDefinition $record): bool => $record->name !== 'Veto');

    expect(fn () => $issuer->create(['issuer_name' => 'Veto', 'issuer_type' => IssuerType::ProfessionalBoard]))
        ->toThrow(RuntimeException::class, 'Title issuer persistence was cancelled.');
    expect(fn () => $issuer->update($savedIssuer, ['issuer_name' => 'Veto']))
        ->toThrow(RuntimeException::class, 'Title issuer persistence was cancelled.');
    expect(fn () => $definition->create(['name' => 'Veto', 'credential_type' => CredentialType::ProfessionalLicense]))
        ->toThrow(RuntimeException::class, 'Credential definition persistence was cancelled.');
    expect(fn () => $definition->update($savedDefinition, ['name' => 'Veto']))
        ->toThrow(RuntimeException::class, 'Credential definition persistence was cancelled.');

    expect($savedIssuer->fresh()->issuer_name)->toBe('Board')
        ->and($savedDefinition->fresh()->name)->toBe('CPA');
});

it('replaces names with one parent persistence and bounded reads while retaining canonical primary ordering', function (): void {
    $person = Person::factory()->create(['name' => 'Original']);
    $action = app(SyncPersonNamesAction::class);
    $action->handle($person, [
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'Initial One', isPrimary: true),
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'Initial Two', isPrimary: true),
    ], 'en');
    $retained = $person->names()->where('full_name', 'Initial One')->sole();
    $saved = 0;
    Person::saved(static function (Person $record) use ($person, &$saved): void {
        if ($record->is($person)) {
            $saved++;
        }
    });
    $rows = [
        new PersonNameData(id: $retained->id, nameType: PersonNameType::Display, fullName: 'Retained Name', isPrimary: true),
        ...array_map(static fn (int $index): PersonNameData => new PersonNameData(
            nameType: PersonNameType::Display,
            fullName: 'Replacement ' . $index,
            isPrimary: $index === 7,
        ), range(1, 7)),
    ];

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $action->handle($person, $rows, 'en');
        $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($saved)->toBe(1)
        ->and(count($reads))->toBeLessThanOrEqual(10)
        ->and($person->names()->count())->toBe(8)
        ->and($retained->fresh()?->full_name)->toBe('Retained Name')
        ->and($retained->fresh()?->is_primary)->toBeFalse()
        ->and($person->names()->where('is_primary', true)->sole()->full_name)->toBe('Replacement 7')
        ->and($person->fresh()?->searchable_name)->toContain('replacement 7')
        ->and($person->fresh()?->searchable_name)->not->toContain('initial two');
});

it('rolls back all replacement names when a child or the final parent save is vetoed', function (): void {
    $person = Person::factory()->create(['name' => 'Original']);
    $action = app(SyncPersonNamesAction::class);
    $action->handle($person, [new PersonNameData(nameType: PersonNameType::Display, fullName: 'Original Alias', isPrimary: true)], 'en');
    $original = $person->names()->sole();
    $searchable = $person->fresh()?->searchable_name;

    PersonName::saving(static fn (PersonName $name): ?bool => $name->full_name === 'Vetoed Child' ? false : null);
    expect(fn () => $action->handle($person, [
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'First Replacement', isPrimary: true),
        new PersonNameData(nameType: PersonNameType::Display, fullName: 'Vetoed Child'),
    ], 'en'))->toThrow(RuntimeException::class, 'Person name persistence was cancelled.')
        ->and($person->names()->sole()->id)->toBe($original->id)
        ->and($person->names()->sole()->is_primary)->toBeTrue()
        ->and($person->fresh()?->searchable_name)->toBe($searchable);

    Person::saving(static fn (Person $record): ?bool => $record->is($person) ? false : null);
    expect(fn () => $action->handle($person, [new PersonNameData(nameType: PersonNameType::Display, fullName: 'New Alias', isPrimary: true)], 'en'))
        ->toThrow(RuntimeException::class, 'Person persistence was cancelled.')
        ->and($person->names()->sole()->id)->toBe($original->id)
        ->and($person->names()->sole()->is_primary)->toBeTrue()
        ->and($person->fresh()?->searchable_name)->toBe($searchable);
});
