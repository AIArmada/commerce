<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardAppealResource\Pages;

use AIArmada\FilamentRewards\Resources\Concerns\PreloadsRewardAdminLookups;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\RewardAppealResource;
use Filament\Resources\Pages\ListRecords;

class ListRewardAppeals extends ListRecords
{
    use PreloadsRewardAdminLookups;

    protected static string $resource = RewardAppealResource::class;

    protected function rewardLookupRecipientSource(): string
    {
        return 'award';
    }
}
