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
        $table = (string) config('chip.database.table_prefix', 'chip_') . 'customers';
        $morphKeyType = (string) config('commerce-support.database.morph_key_type', 'uuid');

        Schema::create($table, function (Blueprint $table) use ($morphKeyType): void {
            $table->uuid('id')->primary();

            if ($morphKeyType === 'ulid') {
                $table->ulidMorphs('subject');
            } elseif ($morphKeyType === 'uuid') {
                $table->uuidMorphs('subject');
            } else {
                $table->numericMorphs('subject');
            }

            $table->nullableUuidMorphs('owner');
            $table->string('chip_customer_id')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['subject_type', 'subject_id']);
        });

        DB::statement("CREATE INDEX chip_customers_metadata_gin_index ON \"{$table}\" USING GIN (\"metadata\")");
    }
};
