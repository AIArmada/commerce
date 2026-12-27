<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

function chipWebhookColumnsMigration(): object
{
    $migration = require dirname(__DIR__, 4) . '/packages/chip/database/migrations/2000_07_01_000003_add_chip_webhook_columns_to_webhook_calls_table.php';

    expect($migration)->toBeObject();

    return $migration;
}

it('adds chip webhook columns even when webhooks are disabled and reruns idempotently', function (): void {
    config()->set('chip.webhooks.enabled', false);
    Schema::dropIfExists('webhook_calls');
    (require dirname(__DIR__, 4) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();

    $migration = chipWebhookColumnsMigration();
    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('webhook_calls', [
        'title',
        'events',
        'callback',
        'public_key',
        'signature',
        'verified',
        'processed',
        'last_error',
        'processing_time_ms',
        'created_on',
        'updated_on',
    ]))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'webhook_calls_owner_created_at_idx'))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'webhook_calls_name_created_at_idx'))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'webhook_calls_status_retry_count_idx'))->toBeTrue();
});

it('fails clearly when the base webhook_calls table is absent', function (): void {
    Schema::dropIfExists('webhook_calls');

    $migration = chipWebhookColumnsMigration();

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'webhook_calls table must exist');
});
