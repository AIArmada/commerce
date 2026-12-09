<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_term_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_term_id')->index();
            $table->string('policy_code', 64);
            $table->boolean('is_enabled')->default(true);
            $table->timestampsTz();

            $table->unique(['event_term_id', 'policy_code']);
        });
    }
};
