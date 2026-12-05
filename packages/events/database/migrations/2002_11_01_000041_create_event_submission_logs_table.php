<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('events.database.tables.event_submission_logs', 'event_submission_logs'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_submission_id')->index();
            $table->string('action')->index();
            $table->string('performed_by_type')->nullable()->index();
            $table->uuid('performed_by_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });
    }
};
