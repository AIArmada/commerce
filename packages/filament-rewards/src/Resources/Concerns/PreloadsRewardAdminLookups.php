<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\Concerns;

use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;

trait PreloadsRewardAdminLookups
{
    protected function rewardLookupRecipientSource(): string
    {
        return 'none';
    }

    protected function rewardLookupIncludesFraud(): bool
    {
        return false;
    }

    public function getTableRecords(): Collection | Paginator | CursorPaginator
    {
        $records = parent::getTableRecords();
        $items = $records instanceof Collection ? $records : $records->items();
        $cache = app(RewardAdminLookupCache::class);
        $cache->markListed($items);

        match ($this->rewardLookupRecipientSource()) {
            'record' => $cache->preloadRecipients($items),
            'award' => $cache->preloadRecipientsViaAward($items),
            default => null,
        };

        if ($this->rewardLookupIncludesFraud()) {
            $cache->preloadFraudStatuses($items);
        }

        return $records;
    }
}
