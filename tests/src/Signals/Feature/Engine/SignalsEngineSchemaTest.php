<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalDashboard;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(SignalsEngineTestCase::class);

function engineSignalsTables(): array
{
    return [
        (new TrackedProperty)->getTable(),
        (new SignalConsent)->getTable(),
        (new SignalInbox)->getTable(),
        (new SignalHourlyMetric)->getTable(),
        (new SignalProjectionWork)->getTable(),
        (new SignalIdentity)->getTable(),
        (new SignalSession)->getTable(),
        (new SignalEvent)->getTable(),
        (new SignalDailyMetric)->getTable(),
        (new SignalDashboard)->getTable(),
        (new SignalReportExport)->getTable(),
        (new SignalReportSchedule)->getTable(),
        (new SignalSegment)->getTable(),
        (new SavedSignalReport)->getTable(),
        (new SignalAlertRule)->getTable(),
        (new SignalAlertLog)->getTable(),
        (new SignalGoal)->getTable(),
        (new SignalInteractionRule)->getTable(),
        (new SignalAlertDelivery)->getTable(),
    ];
}

it('creates the current signals schema on the engine', function (): void {
    $this->useEngine();

    $info = $this->engineVersionAndIsolation();

    expect($info['version'])->not->toBeEmpty()
        ->and($info['isolation'])->not->toBeEmpty();

    $timeZone = (string) (DB::selectOne('show timezone')->TimeZone ?? '');

    expect($timeZone)->toBe('UTC');

    foreach (engineSignalsTables() as $table) {
        expect(Schema::hasTable($table))->toBeTrue('missing table ' . $table);
    }

    expect(Schema::hasTable('users'))->toBeTrue();
});

it('keeps every signals index name within the engine identifier bound', function (): void {
    $this->useEngine();

    $bound = 63;

    $table = (new SignalEvent)->getTable();
    $indexName = 'signal_events_idem_unique';

    expect(mb_strlen($indexName))->toBeLessThanOrEqual($bound)
        ->and(Schema::hasIndex($table, $indexName))->toBeTrue();

    $match = collect(Schema::getIndexes($table))->firstWhere('name', $indexName);

    expect($match)->not->toBeNull()
        ->and($match['columns'] ?? [])->toEqualCanonicalizing(['tracked_property_id', 'ingestion_source', 'idempotency_key', 'id', 'consent_id'])
        ->and($match['unique'] ?? false)->toBeTrue();

    $definition = DB::selectOne('SELECT i.indnkeyatts AS key_count, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ?', [$indexName]);

    expect((int) $definition->key_count)->toBe(3)
        ->and($definition->definition)->toContain('(idempotency_key, tracked_property_id, ingestion_source) INCLUDE (id, consent_id)');

    $types = collect(DB::select('SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?', [$table]))->pluck('indexdef')->implode(' ');
    expect($types)->toContain('USING brin (created_at)')->toContain('USING gin (properties jsonb_path_ops)');

    $identityIndexes = collect(Schema::getIndexes((new SignalIdentity)->getTable()));
    $sessionIndexes = collect(Schema::getIndexes((new SignalSession)->getTable()));

    expect($identityIndexes->first(static fn (array $index): bool => ($index['unique'] ?? false)
        && collect($index['columns'] ?? [])->sort()->values()->all() === ['external_id', 'tracked_property_id']))->not->toBeNull()
        ->and($sessionIndexes->first(static fn (array $index): bool => ($index['unique'] ?? false)
        && collect($index['columns'] ?? [])->sort()->values()->all() === ['session_identifier', 'tracked_property_id']))->not->toBeNull();

    $anonymousIndex = $identityIndexes->firstWhere('name', 'signal_identity_consent_anon_unique');
    expect($anonymousIndex['columns'] ?? [])->toBe(['tracked_property_id', 'consent_id', 'anonymous_id'])
        ->and($anonymousIndex['unique'] ?? false)->toBeTrue();
    expect(Schema::hasIndex((new SignalIdentity)->getTable(), 'signal_identity_aliases_gin'))->toBeTrue();

    $trackedMatch = collect(Schema::getIndexes((new TrackedProperty)->getTable()))
        ->firstWhere('name', 'sig_tracked_props_scope_type_idx');

    expect($trackedMatch)->not->toBeNull()
        ->and($trackedMatch['columns'] ?? [])->toEqualCanonicalizing(['owner_scope', 'type', 'is_active', 'created_at']);

    $interactionMatch = collect(Schema::getIndexes((new SignalInteractionRule)->getTable()))
        ->firstWhere('name', 'sig_interact_rules_scope_sort_idx');

    expect($interactionMatch)->not->toBeNull()
        ->and($interactionMatch['columns'] ?? [])->toEqualCanonicalizing(['owner_scope', 'tracked_property_id', 'is_active', 'sort_order', 'created_at']);

    $inboxIndexes = collect(Schema::getIndexes((new SignalInbox)->getTable()));
    $projectionIndexes = collect(Schema::getIndexes((new SignalProjectionWork)->getTable()));

    expect($inboxIndexes->firstWhere('name', 'signal_inbox_global_ready_idx')['columns'] ?? [])->toBe(['status', 'available_at', 'id'])
        ->and($inboxIndexes->firstWhere('name', 'signal_inbox_owner_ready_idx')['columns'] ?? [])->toBe(['owner_type', 'owner_id', 'status', 'available_at', 'id'])
        ->and($projectionIndexes->firstWhere('name', 'signal_projection_owner_ready_idx')['columns'] ?? [])->toBe(['owner_type', 'owner_id', 'id']);

    foreach (engineSignalsTables() as $signalsTable) {
        foreach (Schema::getIndexes($signalsTable) as $index) {
            expect(mb_strlen((string) $index['name']))->toBeLessThanOrEqual($bound, 'index too long: ' . $index['name']);
        }
    }
});
