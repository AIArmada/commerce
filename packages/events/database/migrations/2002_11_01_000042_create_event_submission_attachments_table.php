<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('events.database.tables.event_submission_attachments', 'event_submission_attachments'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_submission_id')->index();
            $table->uuid('file_id')->nullable()->index();
            $table->text('url')->nullable();
            $table->string('name')->nullable();
            $table->string('mime_type')->nullable();
            $table->integer('size')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
        });
    }
};
