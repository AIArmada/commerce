<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('affiliates.database.tables.commission_rules', 'affiliate_commission_rules');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_id')->nullable();
            $table->string('name');
            $table->string('rule_type');
            $table->integer('priority')->default(0);

            $table->jsonb('conditions');

            $table->string('commission_type');
            $table->integer('commission_value');
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('is_active')->default(true);

            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index(['program_id', 'is_active', 'priority']);
            $table->index('rule_type');
        });
    }
};
