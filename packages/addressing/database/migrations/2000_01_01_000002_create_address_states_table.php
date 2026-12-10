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
        Schema::create('states', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('country_id')->index();
            $table->string('name');
            $table->string('country_code', 2)->nullable();
            $table->string('code', 5)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
            $table->unique(['country_id', 'code']);
        });

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $states = $grammar->wrapTable('states');

        $index = $grammar->wrap($connection->getTablePrefix() . 'states_name_lower_index');
        DB::statement("CREATE INDEX {$index} ON {$states} (LOWER(\"name\"))");
    }
};
