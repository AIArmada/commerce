<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('address_area_state_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('address_area_id')->index();
            $table->foreignUuid('state_id')->index();
            $table->string('hierarchy_type', 50)->default('')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->unique(['address_area_id', 'state_id', 'hierarchy_type']);
        });
    }
};
