<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use AIArmada\References\Models\ReferenceContributor;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CustomTableReference extends Reference
{
    protected $table = 'custom_table_references';
}

final class CustomTableReferenceContributor extends ReferenceContributor
{
    /**
     * @return BelongsTo<CustomTableReference, $this>
     */
    public function reference(): BelongsTo
    {
        return $this->belongsTo(CustomTableReference::class, 'reference_id');
    }
}

function createCustomTableReferencesTable(): void
{
    Schema::dropIfExists('custom_table_references');
    Schema::create('custom_table_references', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableUuidMorphs('owner');
        $table->string('type')->index();
        $table->string('record_kind', 20)->default('work')->index();
        $table->unsignedInteger('edition_number')->nullable();
        $table->string('edition_label')->nullable();
        $table->string('status', 20)->default('draft');
        $table->string('title');
        $table->string('slug');
        $table->string('publisher')->nullable();
        $table->integer('year')->nullable();
        $table->string('isbn', 20)->nullable();
        $table->text('description')->nullable();
        $table->string('url')->nullable();
        $table->string('language', 10)->nullable();
        $table->uuid('parent_id')->nullable()->index();
        $table->jsonb('reference_parts')->nullable();
        $table->jsonb('metadata')->nullable();
        $table->timestampTz('published_at')->nullable();
        $table->timestampTz('verified_at')->nullable();
        $table->timestampTz('rejected_at')->nullable();
        $table->timestampTz('last_state_change_at')->nullable();
        $table->uuid('verified_by')->nullable()->index();
        $table->timestampsTz();
    });
}

test('custom-table reference subclasses save hierarchy, contributors, and cascade delete', function (): void {
    createCustomTableReferencesTable();
    config()->set('references.owner.enabled', true);
    $owner = User::query()->create([
        'name' => 'Custom Reference Owner',
        'email' => 'custom-reference-' . uniqid() . '@example.test',
        'password' => 'secret',
    ]);

    try {
        OwnerContext::withOwner($owner, function (): void {
            $root = CustomTableReference::create([
                'type' => ReferenceType::Book,
                'status' => ReferenceStatus::Draft,
                'title' => 'Custom Root',
            ]);
            $child = CustomTableReference::create([
                'type' => ReferenceType::Book,
                'status' => ReferenceStatus::Draft,
                'title' => 'Custom Child',
                'record_kind' => ReferenceRecordKind::Edition,
                'parent_id' => $root->getKey(),
            ]);
            $contributorUser = User::query()->create([
                'name' => 'Custom Contributor',
                'email' => 'custom-contributor-' . uniqid() . '@example.test',
                'password' => 'secret',
            ]);

            $contributor = new CustomTableReferenceContributor([
                'reference_id' => $root->getKey(),
                'contributor_type' => $contributorUser->getMorphClass(),
                'contributor_id' => $contributorUser->getKey(),
                'role' => ReferenceContributorRole::Author,
            ]);

            expect($contributor->save())->toBeTrue()
                ->and($root->getKey())->not->toBeNull()
                ->and($child->parent_id)->toBe($root->getKey())
                ->and(CustomTableReferenceContributor::query()->count())->toBe(1);

            expect($root->delete())->toBeTrue();

            expect(CustomTableReference::query()->withoutOwnerScope()->count())->toBe(0)
                ->and(Reference::query()->withoutOwnerScope()->count())->toBe(0)
                ->and(DB::table('reference_contributors')->count())->toBe(0);
        });
    } finally {
        Schema::dropIfExists('custom_table_references');
    }
});
