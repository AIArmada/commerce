<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\ConnectionDriver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('affiliates.database.tables.affiliates', 'affiliates');
        $jsonType = commerce_json_column_type('affiliates');
        $connection = Schema::getConnection();

        if (! in_array(ConnectionDriver::name($connection), ['pgsql', 'sqlite'], true)) {
            throw new RuntimeException('Affiliate code uniqueness requires PostgreSQL or SQLite; MySQL and MariaDB are not supported.');
        }

        Schema::create($tableName, function (Blueprint $table) use ($jsonType): void {
            $table->uuid('id')->primary();
            $table->string('code', 64)->index();
            $table->string('handle', 40)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('status', 32)->default('draft')->index();
            $table->string('registration_approval_mode', 16)->default('admin');
            $table->string('commission_type', 24)->default('percentage')->index();
            $table->unsignedInteger('commission_rate')->default(0); // cents or basis points
            $table->string('currency', 3)->default(config('affiliates.currency.default', 'USD'))->index();
            // Neutral purpose marker: null (or 'general') means ordinary
            // commercial participation. Hosts tag non-commercial profiles
            // (attribution-only, reward-recipient, system) with their own
            // opaque values; every commercial selector below excludes them.
            $table->string('purpose', 32)->nullable()->index();
            $table->uuid('parent_affiliate_id')->nullable()->index();
            $table->foreignUuid('rank_id')->nullable()->index();
            $table->integer('network_depth')->default(0);
            $table->integer('direct_downline_count')->default(0);
            $table->integer('total_downline_count')->default(0);
            $table->string('default_voucher_code', 64)->nullable();
            $table->string('payout_terms')->nullable();
            $table->string('tracking_domain')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->string('registration_actor_type')->nullable();
            $table->string('registration_actor_id', 64)->nullable();
            $table->index(['registration_actor_type', 'registration_actor_id']);
            $table->{$jsonType}('metadata')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('identity_sealed_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'activated_at'], 'affiliates_active_idx');
            $table->index(['registration_approval_mode', 'status'], 'affiliates_open_approval_idx');
        });

        $grammar = $connection->getQueryGrammar();
        $indexName = mb_substr($tableName, 0, 40) . '_code_ci_unique';
        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (LOWER(%s))',
            $grammar->wrap($indexName),
            $grammar->wrapTable($tableName),
            $grammar->wrap('code'),
        ));
    }
};
