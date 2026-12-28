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
        $tableName = config('affiliates.database.tables.programs', 'affiliate_programs');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('status')->default('draft');
            $table->string('visibility', 32)->default('private');
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->boolean('requires_approval')->default(true);
            $table->integer('default_commission_rate_basis_points')->default(1000);
            $table->string('commission_type')->default('percentage');
            $table->integer('cookie_lifetime_days')->default(30);
            $table->char('currency', 3)->nullable();
            $table->string('terms_url')->nullable();

            $table->nullableUuidMorphs('owner');

            $table->jsonb('eligibility_rules')->nullable();
            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index('status');
        });

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX affiliate_programs_owner_slug_unique ON %s (owner_type, owner_id, slug) NULLS NOT DISTINCT',
            $tableName,
        ));
    }
};
