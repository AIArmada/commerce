<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\Concerns;

use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;

/**
 * Preloads the visible page's recipient labels and marks its rows as already
 * scoped by the table query. Direct-record authorization still runs the
 * scoped existence check because the cache is request-scoped, not global.
 */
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
