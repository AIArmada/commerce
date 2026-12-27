<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('communications.database.tables.preferences', 'communication_preferences');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('recipient_type');
            $table->string('recipient_id');
            $table->string('channel')->nullable();
            $table->string('category')->nullable();
            $table->string('scope_type')->nullable();
            $table->string('scope_key')->nullable();
            $table->string('locale')->nullable();
            $table->string('timezone')->nullable();
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('quiet_hours_timezone')->nullable();
            $table->timestampTz('enabled_at')->nullable()->index();
            $table->timestampTz('disabled_at')->nullable();
            $table->timestampTz('opted_in_at')->nullable();
            $table->timestampTz('opted_out_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->string('source')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['recipient_type', 'recipient_id']);

            $table->index(['owner_type', 'owner_id', 'channel', 'category']);
            $table->index(['scope_type', 'scope_key']);
        });

        $connection = Schema::connection($this->getConnection())->getConnection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        $connection->statement(
            'CREATE UNIQUE INDEX '
            . $grammar->wrap('communication_preferences_exact_key_unique')
            . ' ON ' . $table . ' (owner_type, owner_id, recipient_type, recipient_id, channel, category, scope_type, scope_key) NULLS NOT DISTINCT'
        );
    }
};
