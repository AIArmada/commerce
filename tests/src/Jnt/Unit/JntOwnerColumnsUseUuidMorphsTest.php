<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('uses nullableMorphs for JNT owner columns', function (): void {
    $repoRoot = dirname(__DIR__, 4);

    // Check the initial migration files which already include owner columns
    $ordersMigration = $repoRoot . '/packages/jnt/database/migrations/2001_04_01_000001_create_jnt_orders_table.php';
    $itemsMigration = $repoRoot . '/packages/jnt/database/migrations/2001_04_01_000002_create_jnt_order_items_table.php';
    $parcelsMigration = $repoRoot . '/packages/jnt/database/migrations/2001_04_01_000003_create_jnt_order_parcels_table.php';
    $eventsMigration = $repoRoot . '/packages/jnt/database/migrations/2001_04_01_000004_create_jnt_tracking_events_table.php';
    $webhooksMigration = $repoRoot . '/packages/jnt/database/migrations/2001_04_01_000005_add_jnt_webhook_columns_to_webhook_calls_table.php';

    $orders = file_get_contents($ordersMigration);
    $items = file_get_contents($itemsMigration);
    $parcels = file_get_contents($parcelsMigration);
    $events = file_get_contents($eventsMigration);
    $webhooks = file_get_contents($webhooksMigration);

    expect($orders)->toBeString();
    expect($orders)->toContain("nullableMorphs('owner')");
    expect($orders)->not->toContain("nullableUuidMorphs('owner')");

    expect($items)->toBeString();
    expect($items)->toContain("nullableMorphs('owner')");
    expect($items)->not->toContain("nullableUuidMorphs('owner')");

    expect($parcels)->toBeString();
    expect($parcels)->toContain("nullableMorphs('owner')");
    expect($parcels)->not->toContain("nullableUuidMorphs('owner')");

    expect($events)->toBeString();
    expect($events)->toContain("nullableMorphs('owner')");
    expect($events)->not->toContain("nullableUuidMorphs('owner')");

    expect($webhooks)->toBeString();
    expect($webhooks)->not->toContain("nullableMorphs('owner')")
        ->and($webhooks)->not->toContain("'owner_type'")
        ->and($webhooks)->not->toContain("'owner_id'")
        ->and($webhooks)->not->toContain('createSharedWebhookCallsTableIfMissing');
    expect($webhooks)->not->toContain("nullableUuidMorphs('owner')");
});

it('ships the JNT webhook extension columns in its migration', function (): void {
    $create = (string) file_get_contents(dirname(__DIR__, 4) . '/packages/jnt/database/migrations/2001_04_01_000005_add_jnt_webhook_columns_to_webhook_calls_table.php');

    expect($create)->toContain("'tracking_number'")
        ->and($create)->toContain('jnt_webhook_calls_pending_idx');

    expect(Schema::hasColumn('webhook_calls', 'tracking_number'))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'jnt_webhook_calls_pending_idx'))->toBeTrue();
});
