<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Console\Command;

final class PruneSignalsCommand extends Command
{
    protected $signature = 'signals:prune
        {--batch=500 : Rows per batch}
        {--until-empty : Continue draining until no expired rows remain}
        {--max-seconds=0 : Maximum runtime seconds across owners (0 = unlimited)}
        {--max-batches=0 : Maximum batches per owner (0 = unlimited when --until-empty)}
        {--sleep-ms=25 : Pause between batches in milliseconds}
        {--only= : Comma-separated stages: consents,inbox,identities,geo,ip,consent_audit,anonymize,events,sessions,rollups,alerts}
        {--json : Emit structured JSON summary}';

    protected $description = 'Prune expired Signals telemetry and history in bounded batches';

    public function handle(PruneSignalTelemetry $pruner): int
    {
        $maxBatchSize = config('signals.retention.prune.max_batch_size', 10000);
        $ceiling = is_int($maxBatchSize) && $maxBatchSize >= 1 ? $maxBatchSize : 10000;
        $limit = max(1, min($ceiling, (int) $this->option('batch')));

        $untilEmpty = (bool) $this->option('until-empty');
        $maxSeconds = max(0, (int) $this->option('max-seconds'));
        $maxBatches = max(0, (int) $this->option('max-batches'));
        $sleepMs = max(0, (int) $this->option('sleep-ms'));
        $onlyCsv = $this->option('only');
        $onlyStages = PruneSignalTelemetry::parseStages(is_string($onlyCsv) ? $onlyCsv : null);

        if ($onlyStages !== null) {
            $unknown = array_values(array_diff($onlyStages, PruneSignalTelemetry::STAGES));

            if ($unknown !== []) {
                $this->error('Unknown Signals prune stage(s): ' . implode(', ', $unknown));

                return self::FAILURE;
            }
        }

        $asJson = (bool) $this->option('json');

        $drainMode = $untilEmpty || $maxSeconds > 0 || $maxBatches > 0 || $onlyStages !== null || $asJson;

        if (! $drainMode) {
            $count = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): int => $pruner->run($limit));
            $this->info("Pruned {$count} Signals records.");

            return self::SUCCESS;
        }

        if (! $untilEmpty && $maxBatches === 0 && $maxSeconds === 0) {
            $maxBatches = 1;
        }

        $startedAt = hrtime(true);
        $deadlineNs = $maxSeconds > 0 ? $startedAt + ($maxSeconds * 1_000_000_000) : null;
        $remainingBatches = $maxBatches;

        $counts = [];
        $totalBatches = 0;
        $hasMore = false;

        $results = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->forEach(
            static function () use ($pruner, $limit, $deadlineNs, &$remainingBatches, $maxBatches, $sleepMs, $onlyStages, &$hasMore): array {
                $ownerMaxSeconds = 0;

                if ($deadlineNs !== null) {
                    $remainingNs = $deadlineNs - hrtime(true);

                    if ($remainingNs <= 0) {
                        $hasMore = true;

                        return ['counts' => [], 'batches' => 0, 'has_more' => true, 'elapsed_ms' => 0.0];
                    }

                    $ownerMaxSeconds = max(1, (int) ceil($remainingNs / 1_000_000_000));
                }

                $ownerMaxBatches = $maxBatches > 0 ? max(0, $remainingBatches) : 0;

                if ($maxBatches > 0 && $ownerMaxBatches === 0) {
                    $hasMore = true;

                    return ['counts' => [], 'batches' => 0, 'has_more' => true, 'elapsed_ms' => 0.0];
                }

                $result = $pruner->runDrain(
                    batchSize: $limit,
                    maxSeconds: $ownerMaxSeconds,
                    maxBatches: $ownerMaxBatches,
                    sleepMs: $sleepMs,
                    onlyStages: $onlyStages,
                );

                if ($maxBatches > 0) {
                    $remainingBatches = max(0, $remainingBatches - $result['batches']);
                }

                return $result;
            },
        );

        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }

            foreach (($result['counts'] ?? []) as $stage => $delta) {
                $counts[$stage] = ($counts[$stage] ?? 0) + (int) $delta;
            }

            $totalBatches += (int) ($result['batches'] ?? 0);
            $hasMore = $hasMore || (bool) ($result['has_more'] ?? false);
        }

        $totalPruned = array_sum($counts);
        $elapsedMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);

        if ($asJson) {
            $this->line(json_encode([
                'counts' => $counts,
                'total' => $totalPruned,
                'batches' => $totalBatches,
                'has_more' => $hasMore,
                'elapsed_ms' => $elapsedMs,
            ], JSON_THROW_ON_ERROR));
        } else {
            $suffix = $hasMore ? ' (more remaining)' : '';
            $this->info("Pruned {$totalPruned} Signals records in {$totalBatches} batch(es){$suffix}.");
        }

        return self::SUCCESS;
    }
}
