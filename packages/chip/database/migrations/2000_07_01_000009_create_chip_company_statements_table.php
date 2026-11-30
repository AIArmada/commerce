<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tablePrefix = config('chip.database.table_prefix', 'chip_');

        Schema::create($tablePrefix . 'company_statements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 32);

            $table->string('format', 32);
            $table->string('timezone', 64);
            $table->boolean('is_test')->default(false);
            $table->uuid('company_uid');
            $table->text('query_string')->nullable();
            $table->string('status', 24);
            $table->string('download_url', 500)->nullable();

            // Lifecycle timestamps from API (unix seconds)
            $table->bigInteger('began_on')->nullable();
            $table->bigInteger('finished_on')->nullable();
            $table->bigInteger('created_on');
            $table->bigInteger('updated_on');

            $table->nullableMorphs('owner');

            $table->timestampsTz();

            $table->index(['status', 'is_test']);
            $table->index('company_uid');
            $table->index('created_on');
        });
    }
};
