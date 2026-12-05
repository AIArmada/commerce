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
        $tableName = (string) config('persons.database.tables.affiliations', 'affiliations');
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $columns = ['affiliatable_type', 'affiliatable_id'];

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('gen_random_uuid()'))->primary();
            $table->string('affiliatable_type');
            $table->uuid('affiliatable_id');
            $table->uuid('institution_id')->nullable()->index();
            $table->string('affiliation_type', 50)->nullable();
            $table->string('position', 50)->nullable();
            $table->date('joined_at')->nullable();
            $table->date('left_at')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestampsTz();

            $table->index(['affiliatable_type', 'affiliatable_id']);
            $table->index(['affiliatable_type', 'affiliatable_id', 'is_primary'], 'affiliations_target_primary_index');
        });

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (%s) WHERE %s IS TRUE',
            $grammar->wrap('affiliations_primary_unique'),
            $grammar->wrapTable($tableName),
            implode(', ', array_map($grammar->wrap(...), $columns)),
            $grammar->wrap('is_primary'),
        ));
    }
};
