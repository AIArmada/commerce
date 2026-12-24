<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Console\Command;

final class ProcessSignalInboxCommand extends Command
{
    protected $signature = 'signals:process-inbox
        {--limit= : Maximum receipts to process (default: signals.ingestion.batch.worker_limit)}
        {--chunk= : Receipts per chunk transaction (default: signals.ingestion.batch.chunk_size; clamped 16..256)}
        {--max-seconds= : Wall-clock budget in seconds (default: signals.ingestion.batch.max_seconds; 0 = unlimited)}
        {--retry= : Requeue an explicitly selected quarantined receipt}';

    protected $description = 'Process durable Signals inbox receipts with bounded transactional claims';

    public function handle(ProcessSignalInbox $processor): int
    {
        $retry = $this->option('retry');

        if (is_string($retry) && $retry !== '') {
            $count = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): int => $processor->requeue($retry));
            $this->line("Requeued {$count} receipt(s).");

            return $count === 1 ? self::SUCCESS : self::FAILURE;
        }

        $limitOption = $this->option('limit');
        $limit = (int) ($limitOption === null || $limitOption === '' ? config('signals.ingestion.batch.worker_limit', 1000) : $limitOption);

        $chunkOption = $this->option('chunk');
        $chunkSize = $chunkOption === null || $chunkOption === '' ? null : (int) $chunkOption;

        $maxSecondsOption = $this->option('max-seconds');
        $maxSeconds = max(0, (int) ($maxSecondsOption === null || $maxSecondsOption === '' ? config('signals.ingestion.batch.max_seconds', 0) : $maxSecondsOption));
        $deadlineNs = $maxSeconds > 0 ? (int) hrtime(true) + ($maxSeconds * 1_000_000_000) : null;

        $counts = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): array => $processor->run($limit, $chunkSize, $deadlineNs));
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
