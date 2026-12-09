<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use Illuminate\Console\Command;

final class ProcessSignalInboxCommand extends Command
{
    protected $signature = 'signals:process-inbox {--limit=100}';

    protected $description = 'Process durable Signals inbox receipts with bounded transactional claims';

    public function handle(ProcessSignalInbox $processor): int
    {
        $counts = (new OwnerBatchRunner(SignalInbox::class, 'signals.owner'))->run(fn (): array => $processor->run((int) $this->option('limit')));
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
