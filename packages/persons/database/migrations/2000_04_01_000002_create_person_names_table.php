<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('persons.database.tables.person_names', 'person_names');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('person_id')->index();
            $table->string('name_type', 50);
            $table->string('full_name');
            $table->string('language_code', 10);
            $table->boolean('is_primary')->default(false);
            $table->timestampsTz();

            $table->index(['person_id', 'name_type']);
            $table->index(['person_id', 'is_primary'], 'person_names_person_primary_index');
        });

        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $columns = ['person_id', 'name_type', 'language_code'];

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (%s) WHERE %s IS TRUE',
            $grammar->wrap('person_names_primary_unique'),
            $grammar->wrapTable($tableName),
            implode(', ', array_map($grammar->wrap(...), $columns)),
            $grammar->wrap('is_primary'),
        ));
    }
};
