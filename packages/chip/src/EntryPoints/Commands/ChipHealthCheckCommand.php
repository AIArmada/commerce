<?php

declare(strict_types=1);

namespace AIArmada\Chip\EntryPoints\Commands;

use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\ChipSendService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class ChipHealthCheckCommand extends Command
{
    protected $signature = 'chip:health
                            {--collect : Check only CHIP Collect API}
                            {--send : Check only CHIP Send API}';

    protected $description = 'Check CHIP API connectivity and configuration';

    public function handle(): int
    {
        $this->info('🔍 CHIP API Health Check');

        $checkCollect = ! $this->option('send') || $this->option('collect');
        $checkSend = ! $this->option('collect') || $this->option('send');

        $allHealthy = true;

        if ($checkCollect) {
            if (config('chip.collect.api_key') && config('chip.collect.brand_id')) {
                $this->line('📦 <fg=cyan>Checking CHIP Collect API...</>');
                $collectHealthy = $this->checkCollectApi();
                if (! $collectHealthy) {
                    $allHealthy = false;
                }
                $this->newLine();
            } else {
                $this->line('📦 <fg=yellow>CHIP Collect API...</>');
                $this->info('   ⏭️  Skipped (credentials not configured)');
                $this->newLine();
            }
        }

        if ($checkSend) {
            if (config('chip.send.api_key') && config('chip.send.api_secret')) {
                $this->line('💸 <fg=cyan>Checking CHIP Send API...</>');
                $sendHealthy = $this->checkSendApi();
                if (! $sendHealthy) {
                    $allHealthy = false;
                }
                $this->newLine();
            } else {
                $this->line('💸 <fg=yellow>CHIP Send API...</>');
                $this->info('   ⏭️  Skipped (credentials not configured)');
                $this->newLine();
            }
        }

        if ($this->option('verbose')) {
            $this->displayConfiguration();
            $this->newLine();
        }

        if ($allHealthy) {
            $this->info('✅ All systems operational');

            return self::SUCCESS;
        }

        $this->error('❌ Some systems are experiencing issues');

        return self::FAILURE;
    }

    protected function checkCollectApi(): bool
    {
        try {
            $service = app(ChipCollectService::class);
        } catch (RuntimeException $e) {
            $this->error('   ❌ Configuration error');

            if ($this->option('verbose')) {
                $this->line("      Error: {$e->getMessage()}");
            }

            return false;
        }

        $this->info('   ✅ Service configured');

        try {
            $methods = $service->getPaymentMethods();
            $this->info('   ✅ API reachable');
            if ($this->option('verbose')) {
                $availableMethods = $methods['available_payment_methods'] ?? [];
                $this->line('      Available payment methods: ' . count($availableMethods));
            }
        } catch (Throwable $e) {
            $this->warn('   ⚠️  API connectivity issue');
            if ($this->option('verbose')) {
                $this->line("      Error: {$e->getMessage()}");
            }
        }

        return true;
    }

    protected function checkSendApi(): bool
    {
        try {
            $service = app(ChipSendService::class);
        } catch (RuntimeException $e) {
            $this->error('   ❌ Configuration error');

            if ($this->option('verbose')) {
                $this->line("      Error: {$e->getMessage()}");
            }

            return false;
        }

        $this->info('   ✅ Service configured');

        try {
            $accounts = $service->listAccounts();
            $this->info('   ✅ API reachable');
            if ($this->option('verbose')) {
                $this->line('      Accounts retrieved: ' . count($accounts));
            }
        } catch (Throwable $e) {
            $this->warn('   ⚠️  API connectivity issue');
            if ($this->option('verbose')) {
                $this->line("      Error: {$e->getMessage()}");
            }
        }

        return true;
    }

    protected function displayConfiguration(): void
    {
        $this->line('⚙️  <fg=cyan>Configuration Status</>');

        $environment = config('chip.environment', 'sandbox');
        $this->line("   Environment: <fg=yellow>{$environment}</>");

        $loggingEnabled = config('chip.logging.log_requests', false);
        $status = $loggingEnabled ? '<fg=green>Enabled</>' : '<fg=red>Disabled</>';
        $this->line("   Logging: {$status}");
    }
}
