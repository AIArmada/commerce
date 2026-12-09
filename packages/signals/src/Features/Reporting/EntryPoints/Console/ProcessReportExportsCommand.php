<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Illuminate\Console\Command;

final class ProcessReportExportsCommand extends Command
{
    protected $signature = 'signals:process-report-exports {--limit=10}';

    protected $description = 'Generate bounded asynchronous analytics exports and remove expired artifacts';

    public function handle(ProcessReportExports $processor): int
    {
        $counts = (new OwnerBatchRunner(SignalReportExport::class, 'signals.owner'))->run(fn (): array => $processor->run((int) $this->option('limit')));
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
