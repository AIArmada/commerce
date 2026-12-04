<?php

declare(strict_types=1);

use AIArmada\Addressing\Support\AddressingTableResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = AddressingTableResolver::resolve('snapshots');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('address_id')->nullable()->index();
            $table->uuidMorphs('snapshotable');
            $table->string('reason')->nullable()->index();
            $table->string('label')->nullable();
            $table->string('line1')->nullable();
            $table->string('line2')->nullable();
            $table->string('line3')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country')->nullable();
            $table->string('country_code', 2)->nullable()->index();
            $table->text('formatted_address')->nullable();
            $table->jsonb('formatted_lines')->nullable();
            $table->jsonb('components')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('google_place_id')->nullable()->index();
            $table->string('google_feature_id')->nullable()->index();
            $table->string('google_cid')->nullable()->index();
            $table->string('google_entity_id')->nullable()->index();
            $table->text('google_maps_url')->nullable();
            $table->text('waze_url')->nullable();
            $table->jsonb('navigation_links')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
        });
    }
};
