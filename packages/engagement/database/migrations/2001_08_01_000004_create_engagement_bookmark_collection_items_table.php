<?php

/**
 * Creates the engagement_bookmark_collection_items table.
 * Part of the aiarmada/engagement package.
 *
 * @see https://github.com/aiarmada/engagement/docs
 */
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_bookmark_collection_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('bookmark_collection_id')->index();
            $table->uuid('bookmark_id')->index();
            $table->integer('sort_order')->default(0);
            $table->text('notes')->nullable();
            $table->timestampTz('added_at')->nullable()->index();
            $table->timestampTz('removed_at')->nullable()->index();
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();
            $table->unique(['bookmark_collection_id', 'bookmark_id', 'owner_type', 'owner_id'], 'engagement_collection_items_unique');
        });

        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (bookmark_collection_id, bookmark_id) WHERE owner_type IS NULL AND owner_id IS NULL',
            $grammar->wrap($connection->getTablePrefix() . 'engagement_collection_items_global_unique'),
            $grammar->wrapTable('engagement_bookmark_collection_items'),
        ));
    }
};
