<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Console;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use Illuminate\Console\Command;

final class ReconcileAffiliateConversionsCommand extends Command
{
    protected $signature = 'affiliates:reconcile-conversions';

    protected $description = 'Reconcile recorded affiliate conversions against authoritative merchant sales';

    public function handle(ConversionReconciliation $reconciliation): int
    {
        $created = $reconciliation->run();

        $this->info("Recorded {$created} new reconciliation discrepanc" . ($created === 1 ? 'y' : 'ies') . '.');

        return self::SUCCESS;
    }
}
