<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Illuminate\Support\Facades\Schema;

uses(SignalsTestCase::class);

it('uses a short explicit unique index for the idempotency scope', function (): void {
    $table = (new SignalEvent)->getTable();
    $indexName = 'signal_events_idem_unique';

    $indexes = Schema::getIndexes($table);
    $match = collect($indexes)->firstWhere('name', $indexName);

    expect($match)->not->toBeNull()
        ->and($match['columns'] ?? [])->toEqualCanonicalizing(['tracked_property_id', 'ingestion_source', 'idempotency_key'])
        ->and($match['unique'] ?? false)->toBeTrue();
});
