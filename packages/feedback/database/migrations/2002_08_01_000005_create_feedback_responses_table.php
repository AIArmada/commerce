<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addJsonColumn = function (Blueprint $table, string $column): void {
            $table->jsonb($column)->nullable();
        };

        $schema = Schema::connection($this->getConnection());
        $schema->create('feedback_responses', function (Blueprint $table) use ($addJsonColumn): void {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');

            $table->foreignUuid('feedback_form_id')->index();
            $table->foreignUuid('feedback_invitation_id')->nullable()->index();

            $table->nullableUuidMorphs('subject');
            $table->nullableUuidMorphs('respondent');

            $table->string('status')->index();
            $table->boolean('enforce_respondent_uniqueness')->default(false);
            $table->boolean('is_anonymous')->default(false);
            $table->boolean('is_editable')->default(false);

            $table->decimal('score', 10, 2)->nullable();
            $table->decimal('max_score', 10, 2)->nullable();

            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->timestampTz('marked_spam_at')->nullable();

            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();

            $addJsonColumn($table, 'metadata');

            $table->timestampsTz();

            $table->index(['feedback_form_id', 'status']);
            $table->index(['submitted_at']);
            $table->index(['feedback_form_id', 'respondent_type', 'respondent_id']);
        });

        $connection = $schema->getConnection();

        $columns = ['feedback_form_id', 'respondent_type', 'respondent_id'];
        $grammar = $connection->getQueryGrammar();
        $wrappedColumns = implode(', ', array_map($grammar->wrap(...), $columns));

        $connection->statement(sprintf(
            'create unique index %s on %s (%s) where %s in (\'submitted\', \'reviewed\') and %s IS TRUE',
            $grammar->wrap($connection->getTablePrefix() . 'feedback_responses_form_respondent_unique'),
            $grammar->wrapTable('feedback_responses'),
            $wrappedColumns,
            $grammar->wrap('status'),
            $grammar->wrap('enforce_respondent_uniqueness'),
        ));
    }
};
