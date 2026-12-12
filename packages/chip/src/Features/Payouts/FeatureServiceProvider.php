<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts;

use AIArmada\Chip\Features\Payouts\Actions\CreateBankAccount;
use AIArmada\Chip\Features\Payouts\Actions\CreateSendInstruction;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CreateBankAccount::class);
        $this->app->bind(CreateSendInstruction::class);
    }
}
