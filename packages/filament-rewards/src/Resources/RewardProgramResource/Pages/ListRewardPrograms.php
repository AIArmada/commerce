<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardProgramResource\Pages;

use AIArmada\FilamentRewards\Resources\Concerns\PreloadsRewardAdminLookups;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\RewardProgramResource;
use Filament\Resources\Pages\ListRecords;

class ListRewardPrograms extends ListRecords
{
    use PreloadsRewardAdminLookups;

    protected static string $resource = RewardProgramResource::class;
}
