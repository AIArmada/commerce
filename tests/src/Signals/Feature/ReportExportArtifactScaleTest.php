<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTransactionTestCase;
use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTransactionTestCase::class);

it('bounds a 10000 artifact due population to a single limited claimed batch', function (): void {
    $owner = User::query()->firstOrFail();
    $artifactTable = (new SignalReportExportArtifact)->getTable();
    $now = CarbonImmutable::now();
    $ids = [];
    $rows = [];

    foreach (range(1, 10000) as $index) {
        $id = (string) Str::uuid7();
        $exportId = (string) Str::uuid7();
        $token = (string) Str::uuid7();
        $ids[] = $id;
        $rows[] = [
            'id' => $id,
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'export_id' => $exportId,
            'claim_token' => $token,
            'storage_path' => 'signals/exports/' . $exportId . '/' . $token . '.enc',
            'status' => ReportExportArtifactStatus::CleanupPending->value,
            'content_bytes' => 10,
            'lease_until' => null,
            'cleanup_token' => null,
            'cleanup_attempts' => 0,
            'cleanup_available_at' => $now,
            'last_failure_code' => null,
            'retired_at' => $now,
            'purged_at' => null,
            'write_started_at' => null,
            'writer_terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($rows) === 1000) {
            DB::table($artifactTable)->insert($rows);
            $rows = [];
        }
    }

    if ($rows !== []) {
        DB::table($artifactTable)->insert($rows);
    }

    DB::statement('ANALYZE ' . DB::connection()->getQueryGrammar()->wrapTable($artifactTable));

    $dueQuery = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->where('status', ReportExportArtifactStatus::CleanupPending)
        ->where('cleanup_available_at', '<=', $now)
        ->orderBy('cleanup_available_at')->orderBy('id')->limit(50)
        ->lock('FOR UPDATE SKIP LOCKED');

    $explainRow = DB::selectOne('EXPLAIN (FORMAT JSON) ' . $dueQuery->toSql(), $dueQuery->getBindings());
    $plan = json_decode((string) array_values((array) $explainRow)[0], true, flags: JSON_THROW_ON_ERROR);
    $nodes = [];
    $collectNodes = static function (array $node) use (&$collectNodes, &$nodes): void {
        $nodes[] = $node;

        foreach ($node['Plans'] ?? [] as $child) {
            if (is_array($child)) {
                $collectNodes($child);
            }
        }
    };

    $collectNodes($plan[0]['Plan']);

    $indexScanNames = array_values(array_filter(array_map(
        static fn (array $node): ?string => ($node['Node Type'] ?? null) === 'Index Scan' ? ($node['Index Name'] ?? null) : null,
        $nodes,
    )));
    $nodeTypes = array_map(static fn (array $node): string => (string) ($node['Node Type'] ?? ''), $nodes);

    $sortedIds = $ids;
    sort($sortedIds);
    $expectedFirst50SortedIds = array_slice($sortedIds, 0, 50);

    $memoryBefore = memory_get_peak_usage(true);
    DB::enableQueryLog();
    $result = app(CleanupReportExportArtifacts::class)->run(limit: 50);
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    $memoryAfter = memory_get_peak_usage(true);

    $deletedOurs = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->whereIn('id', $ids)->where('status', ReportExportArtifactStatus::Deleted)->pluck('id')->all();
    $pendingOurs = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->whereIn('id', $ids)->where('status', ReportExportArtifactStatus::CleanupPending)->count();
    sort($deletedOurs);

    expect($indexScanNames)->toContain('sig_export_art_cleanup_due_idx')
        ->and($nodeTypes)->not->toContain('WindowAgg')
        ->and($result['claimed'])->toBe(50)
        ->and($result['already_absent'])->toBe(50)
        ->and($result['deleted'])->toBe(0)
        ->and($result['retry'])->toBe(0)
        ->and($result['deferred'])->toBe(0)
        ->and($deletedOurs)->toBe($expectedFirst50SortedIds)
        ->and($pendingOurs)->toBe(9950)
        ->and($queryCount)->toBeLessThanOrEqual(200)
        ->and($result['duration_ms'])->toBeLessThan(10000)
        ->and($memoryAfter - $memoryBefore)->toBeLessThan(64 * 1024 * 1024);
});
