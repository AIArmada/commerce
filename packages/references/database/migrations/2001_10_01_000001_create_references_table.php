<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('references', function (Blueprint $table): void {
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
            $table->foreignUuid('parent_id')->nullable()->index();
            $table->jsonb('reference_parts')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->timestampTz('last_state_change_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->index();
            $table->timestampsTz();

            $table->index(['type', 'status']);
            $table->index('status', 'references_status_idx');
            $table->index(['status', 'published_at'], 'references_status_published_idx');
            $table->index('updated_at', 'references_updated_at_idx');
        });

        Schema::create('reference_contributors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('reference_id')->index();
            $table->string('contributor_type');
            $table->foreignUuid('contributor_id');
            $table->string('role', 20)->index();
            $table->timestampsTz();

            $table->unique(['reference_id', 'role', 'contributor_type', 'contributor_id'], 'reference_contributors_identity_unique');
            $table->index(['contributor_type', 'contributor_id']);
        });

        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (%s, %s, %s) WHERE %s IS NOT NULL AND %s IS NOT NULL AND %s IS NOT NULL',
            $grammar->wrap('references_slug_owner_unique'),
            $grammar->wrapTable('references'),
            $grammar->wrap('owner_type'),
            $grammar->wrap('owner_id'),
            $grammar->wrap('slug'),
            $grammar->wrap('owner_type'),
            $grammar->wrap('owner_id'),
            $grammar->wrap('slug'),
        ));

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (%s) WHERE %s IS NULL AND %s IS NULL AND %s IS NOT NULL',
            $grammar->wrap('references_slug_global_unique'),
            $grammar->wrapTable('references'),
            $grammar->wrap('slug'),
            $grammar->wrap('owner_type'),
            $grammar->wrap('owner_id'),
            $grammar->wrap('slug'),
        ));
    }
};
