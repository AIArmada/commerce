<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $databaseConfig = config('cashier-chip.database', []);
        $tablePrefix = $databaseConfig['table_prefix'] ?? 'cashier_chip_';
        $tables = $databaseConfig['tables'] ?? [];
        $tableName = $tables['payment_methods'] ?? $tablePrefix . 'payment_methods';
        $morphKeyType = (string) config('commerce-support.database.morph_key_type', 'uuid');

        Schema::create($tableName, function (Blueprint $table) use ($tableName, $morphKeyType): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');

            if ($morphKeyType === 'ulid') {
                $table->ulidMorphs('billable');
            } elseif ($morphKeyType === 'uuid') {
                $table->uuidMorphs('billable');
            } else {
                $table->numericMorphs('billable');
            }

            $table->text('recurring_token');
            $table->string('type')->nullable();
            $table->string('brand')->nullable();
            $table->string('last_four', 4)->nullable();
            $table->boolean('is_default')->default(false);
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['billable_type', 'billable_id', 'is_default'], $tableName . '_billable_default_idx');
        });
    }
};
