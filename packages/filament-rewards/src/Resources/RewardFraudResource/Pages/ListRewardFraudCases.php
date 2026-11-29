<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardFraudResource\Pages;

use AIArmada\FilamentRewards\Resources\Concerns\PreloadsRewardAdminLookups;
use AIArmada\FilamentRewards\Resources\RewardFraudResource\RewardFraudResource;
use Filament\Resources\Pages\ListRecords;

class ListRewardFraudCases extends ListRecords
{
    use PreloadsRewardAdminLookups;

    protected static string $resource = RewardFraudResource::class;

    protected function rewardLookupRecipientSource(): string
    {
        return 'record';
    }

    protected function rewardLookupIncludesFraud(): bool
    {
        return true;
    }
}
