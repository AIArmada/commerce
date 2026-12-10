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
        Schema::create('addressables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('address_id')->index();
            $table->uuidMorphs('addressable');
            $table->string('type')->default('primary')->index();
            $table->string('label')->nullable();
            $table->boolean('is_primary')->default(false)->index();
            $table->timestampTz('valid_from')->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
            $table->unique(['address_id', 'addressable_type', 'addressable_id', 'type'], 'addrbl_link_unique');
            $table->index(['addressable_type', 'addressable_id', 'type'], 'addrbl_type_id_type_idx');
            $table->index(
                ['addressable_type', 'addressable_id', 'is_primary'],
                'addrbl_type_id_primary_idx',
            );
        });

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable('addressables');
        $index = $grammar->wrap($connection->getTablePrefix() . 'addrbl_single_primary_unique');
        DB::statement("CREATE UNIQUE INDEX {$index} ON {$table} (addressable_type, addressable_id, type, owner_type, owner_id) NULLS NOT DISTINCT WHERE is_primary");
    }
};
