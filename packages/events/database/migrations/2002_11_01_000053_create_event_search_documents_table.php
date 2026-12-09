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
        Schema::create('event_search_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('searchable_type')->index();
            $table->string('searchable_id')->index();
            $table->uuid('event_id')->nullable()->index();
            $table->uuid('event_occurrence_id')->nullable()->index();
            $table->uuid('event_session_id')->nullable()->index();
            $table->string('document_type')->index();
            $table->string('title')->nullable();
            $table->text('summary')->nullable();
            $table->text('body')->nullable();
            $table->jsonb('keywords')->nullable();
            $table->jsonb('facets')->nullable();
            $table->jsonb('coordinates')->nullable();
            $table->timestampTz('indexed_at')->nullable();
            $table->timestampTz('stale_at')->nullable();
            $table->string('status')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
            $table->unique(
                ['searchable_type', 'searchable_id', 'document_type'],
                'event_search_documents_identity_unique',
            );
        });

        $connection = DB::connection();
        $searchTable = $connection->getQueryGrammar()->wrapTable('event_search_documents');
        $searchIndex = $connection->getTablePrefix() . 'event_search_documents_facets_gin_default_idx';
        DB::statement("CREATE INDEX {$searchIndex} ON {$searchTable} USING GIN (facets)");
    }
};
