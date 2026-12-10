<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('address_areas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('country_id')->nullable()->index();
            $table->foreignUuid('parent_id')->nullable()->index();
            $table->string('country_code', 2)->index();
            $table->string('type')->index();
            $table->unsignedSmallInteger('level')->nullable()->index();
            $table->string('name');
            $table->string('native_name')->nullable();
            $table->string('code')->nullable()->index();
            $table->string('slug')->index();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('source')->index();
            $table->string('source_id')->index();
            $table->string('parent_source_id')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->jsonb('source_payload')->nullable();
            $table->timestampTz('synced_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->unique(['source', 'source_id']);
            $table->index(['country_code', 'type', 'name']);
        });

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $addressAreas = $grammar->wrapTable('address_areas');

        $index = $grammar->wrap($connection->getTablePrefix() . 'address_areas_name_lower_index');
        DB::statement("CREATE INDEX {$index} ON {$addressAreas} (LOWER(\"name\"))");
        $index2 = $grammar->wrap($connection->getTablePrefix() . 'address_areas_slug_lower_index');
        DB::statement("CREATE INDEX {$index2} ON {$addressAreas} (LOWER(\"slug\"))");
    }
};
