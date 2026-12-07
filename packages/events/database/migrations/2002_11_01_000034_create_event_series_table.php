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
        $tableName = config('events.database.tables.event_series', 'event_series');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner_type')->nullable()->index();
            $table->uuid('owner_id')->nullable()->index();
            $table->string('title');
            $table->string('slug')->nullable()->index();
            $table->text('description')->nullable();
            $table->string('series_type')->index();
            $table->string('status')->index();
            $table->string('visibility')->index();
            $table->boolean('is_dynamic')->default(false);
            $table->jsonb('dynamic_rule_json')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
        });

        $connection = DB::connection();
        $table = $connection->getQueryGrammar()->wrapTable($tableName);
        $connection->statement("CREATE UNIQUE INDEX event_series_owner_slug_unique ON {$table} (owner_type, owner_id, slug) NULLS NOT DISTINCT WHERE slug IS NOT NULL");
    }
};
