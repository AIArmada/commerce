<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(SignalsTestCase::class);

it('uses a short explicit unique index for the idempotency scope', function (): void {
    $table = (new SignalEvent)->getTable();
    $indexName = 'signal_events_idem_unique';

    $indexes = Schema::getIndexes($table);
    $match = collect($indexes)->firstWhere('name', $indexName);

    expect($match)->not->toBeNull()
        ->and($match['columns'] ?? [])->toEqualCanonicalizing(['tracked_property_id', 'ingestion_source', 'idempotency_key', 'id', 'consent_id', 'owner_type', 'owner_id'])
        ->and($match['unique'] ?? false)->toBeTrue();

    $definition = DB::selectOne('SELECT i.indnkeyatts AS key_count, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ?', [$indexName]);

    expect((int) $definition->key_count)->toBe(3)
        ->and($definition->definition)->toContain('(idempotency_key, tracked_property_id, ingestion_source) INCLUDE (id, consent_id, owner_type, owner_id)');
});
