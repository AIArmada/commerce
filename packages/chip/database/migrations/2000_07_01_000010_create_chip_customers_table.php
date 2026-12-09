<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chip_customers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('subject');
            $table->nullableUuidMorphs('owner');
            $table->string('chip_customer_id')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['subject_type', 'subject_id']);
            $table->index('metadata', 'chip_customers_metadata_gin_index', 'gin');
        });
    }
};
