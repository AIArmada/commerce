<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardRecoveryResource\Pages;

use AIArmada\FilamentRewards\Resources\Concerns\PreloadsRewardAdminLookups;
use AIArmada\FilamentRewards\Resources\RewardRecoveryResource\RewardRecoveryResource;
use Filament\Resources\Pages\ListRecords;

class ListRewardRecoveries extends ListRecords
{
    use PreloadsRewardAdminLookups;

    protected static string $resource = RewardRecoveryResource::class;
}
