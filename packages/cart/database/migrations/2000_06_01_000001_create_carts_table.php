<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identifier')->index();
            $table->string('owner_scope')->default('global');
            $table->nullableUuidMorphs('owner');
            $table->string('instance')->default('default')->index();
            $table->jsonb('items')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->integer('version')->default(1)->index();
            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampTz('expired_at')->nullable();
            $table->timestampTz('checked_out_at')->nullable();
            $table->timestampTz('abandoned_at')->nullable();
            $table->uuid('merged_into_id')->nullable();
            $table->timestampsTz();

            $table->unique(['owner_scope', 'identifier', 'instance']);
            $table->index(['identifier', 'instance', 'version'], 'carts_identifier_instance_version_index');
            $table->index('expired_at');
            $table->index('checked_out_at');
            $table->index('abandoned_at');
            $table->index('merged_into_id');
            $table->index('items', 'carts_items_gin_index', 'gin');
            $table->index('conditions', 'carts_conditions_gin_index', 'gin');
            $table->index('metadata', 'carts_metadata_gin_index', 'gin');
        });

        $this->addPostgreSQLIndexes();
    }

    private function addPostgreSQLIndexes(): void
    {
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable('carts');
        $prefix = $connection->getTablePrefix();

        $connection->statement(sprintf(
            "CREATE INDEX %s ON %s (owner_type, owner_id, identifier, instance) INCLUDE (id, version, updated_at, expires_at)",
            $grammar->wrap($prefix . 'carts_lookup_covering'),
            $table,
        ));

        $connection->statement(sprintf(
            "CREATE INDEX %s ON %s (owner_type, owner_id, expires_at, identifier, instance)",
            $grammar->wrap($prefix . 'carts_active'),
            $table,
        ));

        $connection->statement(sprintf(
            "CREATE INDEX %s ON %s (owner_type, owner_id, expires_at) WHERE expires_at IS NOT NULL",
            $grammar->wrap($prefix . 'carts_expired'),
            $table,
        ));

        $connection->statement(sprintf(
            "CREATE INDEX %s ON %s (owner_type, owner_id, updated_at, instance) WHERE items IS NOT NULL AND items NOT IN ('[]'::jsonb, '{}'::jsonb, 'null'::jsonb)",
            $grammar->wrap($prefix . 'carts_analytics'),
            $table,
        ));
    }
};
