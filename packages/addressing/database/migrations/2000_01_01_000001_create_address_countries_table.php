<?php

declare(strict_types=1);

use AIArmada\Addressing\Database\Migrations\LowerIndex;
use AIArmada\Addressing\Support\AddressingTableResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = AddressingTableResolver::resolve('countries');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('iso2', 2)->unique();
            $table->string('name');
            $table->string('phone_code', 5)->nullable();
            $table->string('iso3', 3)->nullable()->unique();
            $table->string('numeric_code', 3)->nullable()->unique();
            $table->string('native')->nullable();
            $table->string('capital')->nullable();
            $table->string('region')->nullable()->index();
            $table->string('subregion')->nullable()->index();
            $table->string('tld')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('emoji')->nullable();
            $table->string('emojiU')->nullable();
            $table->jsonb('translations')->nullable();
            $table->timestamps();
        });

        LowerIndex::create($tableName, 'name', 'countries_name_lower_index');
    }
};
