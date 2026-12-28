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
        $tableName = config('affiliates.database.tables.commission_templates', 'affiliate_commission_templates');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('default_owner_key', 64)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->jsonb('rules');
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();
            $table->index(['is_default', 'is_active']);
        });

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX affiliate_commission_templates_owner_slug_unique ON %s (owner_type, owner_id, slug) NULLS NOT DISTINCT',
            $tableName,
        ));
    }
};
