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
        Schema::create('cities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('country_id')->index();
            $table->foreignUuid('state_id')->nullable()->index();
            $table->string('name')->index();
            $table->string('country_code', 2)->nullable();
            $table->string('state_code', 5)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
            $table->unique(['country_id', 'state_id', 'name']);
        });

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $cities = $grammar->wrapTable('cities');

        $index = $grammar->wrap($connection->getTablePrefix() . 'cities_name_lower_index');
        DB::statement("CREATE INDEX {$index} ON {$cities} (LOWER(\"name\"))");
    }
};
