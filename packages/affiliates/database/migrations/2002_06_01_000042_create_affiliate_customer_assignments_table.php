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
        $tableName = config('affiliates.database.tables.customer_assignments', 'affiliate_customer_assignments');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('affiliate_id')->index();
            $table->uuid('program_id')->nullable()->index();
            $table->string('customer_type', 120);
            $table->string('customer_id', 191);
            $table->string('status', 16)->default('active')->index();
            $table->timestampTz('assigned_at');
            $table->timestampTz('expires_at')->nullable()->index();
            $table->integer('conversion_limit')->nullable();
            $table->integer('conversions_used')->default(0);
            $table->timestampTz('terminated_at')->nullable();
            $table->string('termination_reason')->nullable();
            $table->jsonb('consent')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();

            $table->index(['customer_type', 'customer_id', 'status'], 'affiliate_customer_assignments_customer_idx');
        });

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX affiliate_customer_assignments_active_unique ON %s (owner_type, owner_id, (COALESCE(program_id::text, %s)), customer_type, customer_id) WHERE status = %s',
            $tableName,
            "'__global__'",
            "'active'",
        ));
    }
};
