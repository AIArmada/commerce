<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_threads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('external_thread_id')->nullable();
            $table->string('channel')->nullable();
            $table->string('title')->nullable();
            $table->string('status')->index();
            $table->timestampTz('opened_at');
            $table->timestampTz('last_communication_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['owner_type', 'owner_id', 'status', 'last_communication_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();

        if (Schema::hasTable('communication_threads') && ! Schema::hasIndex('communication_threads', 'communication_threads_thread_owner_unique')) {
            $connection->statement(sprintf(
                'CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (owner_type, owner_id, channel, external_thread_id) WHERE owner_type IS NOT NULL AND owner_id IS NOT NULL AND channel IS NOT NULL AND external_thread_id IS NOT NULL',
                $grammar->wrap('communication_threads_thread_owner_unique'),
                $grammar->wrapTable('communication_threads'),
            ));
        }

        if (Schema::hasTable('communication_threads') && ! Schema::hasIndex('communication_threads', 'communication_threads_thread_global_unique')) {
            $connection->statement(sprintf(
                'CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (channel, external_thread_id) WHERE owner_type IS NULL AND owner_id IS NULL AND channel IS NOT NULL AND external_thread_id IS NOT NULL',
                $grammar->wrap('communication_threads_thread_global_unique'),
                $grammar->wrapTable('communication_threads'),
            ));
        }
    }
};
