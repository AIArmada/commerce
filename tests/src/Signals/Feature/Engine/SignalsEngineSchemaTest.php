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
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalDashboard;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(SignalsEngineTestCase::class);

function engineSignalsModels(): array
{
    return [
        new TrackedProperty,
        new SignalConsent,
        new SignalInbox,
        new SignalHourlyMetric,
        new SignalHourlyActor,
        new SignalProjectionWork,
        new SignalIdentity,
        new SignalSession,
        new SignalEvent,
        new SignalDailyMetric,
        new SignalDailyActor,
        new SignalDashboard,
        new SignalReportExport,
        new SignalReportExportArtifact,
        new SignalReportSchedule,
        new SignalSegment,
        new SavedSignalReport,
        new SignalAlertRule,
        new SignalAlertLog,
        new SignalGoal,
        new SignalInteractionRule,
        new SignalAlertDelivery,
    ];
}

function engineSignalsTables(): array
{
    return array_map(static fn (Model $model): string => $model->getTable(), engineSignalsModels());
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
        ->and($match['columns'] ?? [])->toEqualCanonicalizing(['tracked_property_id', 'ingestion_source', 'idempotency_key', 'id', 'consent_id', 'owner_type', 'owner_id'])
        ->and($match['unique'] ?? false)->toBeTrue();

    $definition = DB::selectOne('SELECT i.indnkeyatts AS key_count, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ?', [$indexName]);

    expect((int) $definition->key_count)->toBe(3)
        ->and($definition->definition)->toContain('(idempotency_key, tracked_property_id, ingestion_source) INCLUDE (id, consent_id, owner_type, owner_id)');

    $types = collect(DB::select('SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?', [$table]))->pluck('indexdef')->implode(' ');
    expect($types)->toContain('USING gin (properties jsonb_path_ops)')->not->toContain('USING brin')->not->toContain('source_event_id')->not->toContain('(source, campaign)');

    $identityIndexes = collect(Schema::getIndexes((new SignalIdentity)->getTable()));
    $sessionIndexes = collect(Schema::getIndexes((new SignalSession)->getTable()));

    expect($identityIndexes->first(static fn (array $index): bool => ($index['unique'] ?? false)
        && collect($index['columns'] ?? [])->sort()->values()->all() === ['consent_id', 'external_id', 'tracked_property_id']))->not->toBeNull()
        ->and($sessionIndexes->first(static fn (array $index): bool => ($index['unique'] ?? false)
        && collect($index['columns'] ?? [])->sort()->values()->all() === ['session_identifier', 'tracked_property_id']))->not->toBeNull();

    $anonymousIndex = $identityIndexes->firstWhere('name', 'signal_identity_consent_anon_unique');
    expect($anonymousIndex['columns'] ?? [])->toBe(['tracked_property_id', 'consent_id', 'anonymous_id'])
        ->and($anonymousIndex['unique'] ?? false)->toBeTrue();
    expect(Schema::hasIndex((new SignalIdentity)->getTable(), 'signal_identity_aliases_gin'))->toBeTrue();

    $trackedMatch = collect(Schema::getIndexes((new TrackedProperty)->getTable()))
        ->firstWhere('name', 'sig_tracked_props_scope_type_idx');

    expect($trackedMatch)->not->toBeNull()
        ->and($trackedMatch['columns'] ?? [])->toEqualCanonicalizing(['owner_type', 'owner_id', 'type', 'is_active', 'created_at']);

    $interactionMatch = collect(Schema::getIndexes((new SignalInteractionRule)->getTable()))
        ->firstWhere('name', 'sig_interact_rules_scope_sort_idx');

    expect($interactionMatch)->not->toBeNull()
        ->and($interactionMatch['columns'] ?? [])->toEqualCanonicalizing(['owner_type', 'owner_id', 'is_active', 'sort_order', 'created_at']);

    $inboxIndexes = collect(Schema::getIndexes((new SignalInbox)->getTable()));
    $projectionIndexes = collect(Schema::getIndexes((new SignalProjectionWork)->getTable()));

    expect($inboxIndexes->firstWhere('name', 'signal_inbox_global_ready_idx')['columns'] ?? [])->toBe(['available_at', 'id'])
        ->and($inboxIndexes->firstWhere('name', 'signal_inbox_owner_ready_idx')['columns'] ?? [])->toBe(['owner_type', 'owner_id', 'available_at', 'id'])
        ->and($projectionIndexes->firstWhere('name', 'signal_projection_owner_ready_idx')['columns'] ?? [])->toEqualCanonicalizing(['owner_type', 'owner_id', 'id', 'tracked_property_id', 'work_kind', 'shard_id'])
        ->and(Schema::hasColumn((new SignalInbox)->getTable(), 'occurred_at'))->toBeTrue()
        ->and(Schema::hasColumn((new SignalReportExport)->getTable(), 'output'))->toBeFalse()
        ->and(Schema::hasColumn((new SignalReportExport)->getTable(), 'claim_token'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExport)->getTable(), 'signal_export_pending_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExport)->getTable(), 'signal_export_processing_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExport)->getTable(), 'signal_export_notice_pending_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExport)->getTable(), 'signal_export_notice_processing_idx'))->toBeTrue()
        ->and(Schema::hasColumn((new SignalReportExportArtifact)->getTable(), 'purged_at'))->toBeTrue()
        ->and(Schema::hasColumn((new SignalReportExportArtifact)->getTable(), 'write_started_at'))->toBeTrue()
        ->and(Schema::hasColumn((new SignalReportExportArtifact)->getTable(), 'writer_terminated_at'))->toBeTrue()
        ->and(Schema::hasColumn((new SignalReportExportArtifact)->getTable(), 'deleted_at'))->toBeFalse()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_export_claim_uniq'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_path_uniq'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_owner_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_cleanup_due_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_cleanup_lease_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_gen_lease_idx'))->toBeTrue()
        ->and(Schema::hasIndex((new SignalReportExportArtifact)->getTable(), 'sig_export_art_purged_idx'))->toBeTrue();

    foreach (engineSignalsTables() as $signalsTable) {
        foreach (Schema::getIndexes($signalsTable) as $index) {
            expect(mb_strlen((string) $index['name']))->toBeLessThanOrEqual($bound, 'index too long: ' . $index['name']);
        }
    }
});

it('uses UUID v7 identities, JSONB and timezone-aware timestamps without foreign keys or soft deletes', function (): void {
    $this->useEngine();

    $jsonColumns = [
        'settings', 'anonymous_aliases', 'traits', 'properties', 'property_types', 'marketing_property_keys',
        'conditions', 'filters', 'event_filters', 'channels', 'destination_keys', 'context', 'channels_notified',
        'delivery_results', 'purposes', 'payload', 'widgets', 'query_specification',
    ];

    foreach (engineSignalsModels() as $model) {
        $table = $model->getTable();
        $columns = collect(DB::select('SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?', [$table]))->keyBy('column_name');
        expect($columns->get('id')->data_type)->toBe('uuid', $table . '.id')
            ->and($columns->get('owner_id')->data_type)->toBe('uuid', $table . '.owner_id')
            ->and($columns->get('owner_id')->is_nullable)->toBe('YES')
            ->and($columns->get('owner_type')->is_nullable)->toBe('YES')
            ->and($columns->has('deleted_at'))->toBeFalse()
            ->and(Schema::getForeignKeys($table))->toBe([]);

        $model->setUniqueIds();
        expect((string) $model->getKey())->toMatch('/\\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/');

        foreach ($columns as $name => $column) {
            if (in_array($name, $jsonColumns, true)) {
                expect($column->data_type)->toBe('jsonb', $table . '.' . $name);
            }

            if (str_ends_with($name, '_at') || in_array($name, ['hour_start', 'session_started_at', 'raw_pruned_before', 'notification_lease_until', 'lease_until'], true)) {
                expect($column->data_type)->toBe('timestamp with time zone', $table . '.' . $name);
            }
        }
    }
});
