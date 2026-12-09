<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $connection = $schema->getConnection();

        $schema->create('communication_references', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('communication_id')->index();
            $table->string('reference_type');
            $table->string('reference_id');
            $table->string('role')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['reference_type', 'reference_id']);
        });

        $grammar = $connection->getQueryGrammar();

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (communication_id, reference_type, reference_id) WHERE role IS NULL',
            $grammar->wrap('communication_references_null_role_unique'),
            $grammar->wrapTable('communication_references'),
        ));

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (communication_id, reference_type, reference_id, role) WHERE role IS NOT NULL',
            $grammar->wrap('communication_references_role_unique'),
            $grammar->wrapTable('communication_references'),
        ));
    }
};
