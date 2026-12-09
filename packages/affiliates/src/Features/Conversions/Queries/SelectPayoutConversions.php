<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutAllocation;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSelection;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutSelectionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class SelectPayoutConversions implements PayoutConversionSelection
{
    public function manual(array $conversionIds, int $connectionIdentity, bool $lockForUpdate = true): PayoutSelectionRecord
    {
        $this->assertConnection($connectionIdentity, true);

        if ($conversionIds === [] || count($conversionIds) !== count(array_unique($conversionIds))) {
            throw new InvalidArgumentException('A payout requires unique conversion IDs.');
        }

        foreach ($conversionIds as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('All conversions must be approved and not already linked to a payout.');
            }
        }

        $query = AffiliateConversion::query()->forOwner(includeGlobal: ! OwnerScopeOverride::suppressIncludeGlobal() && OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->whereIn('id', $conversionIds)
            ->where(static fn ($query) => $query->where('commission_minor', '>', 0)->orWhere(static fn ($adjustments) => $adjustments->where('conversion_type', 'adjustment')->where('commission_minor', '<', 0)))
            ->where('status', ApprovedConversion::value())
            ->whereNull('affiliate_payout_id')
            ->select(['affiliate_id', 'owner_type', 'owner_id', 'commission_currency', 'commission_minor', 'conversion_type'])
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $rows = $query->toBase()->get();

        if ($rows->count() !== count($conversionIds)) {
            throw new InvalidArgumentException('All conversions must be approved and not already linked to a payout.');
        }

        $first = $rows->first();

        if ($first === null) {
            throw new LogicException('Payout conversion selection returned no records.');
        }

        $affiliateId = (string) $first->affiliate_id;
        $ownerType = $first->owner_type === null ? null : (string) $first->owner_type;
        $ownerId = $first->owner_id === null ? null : (string) $first->owner_id;
        $currency = mb_strtoupper((string) $first->commission_currency);
        $total = 0;
        $onlyRewardAwards = true;

        foreach ($rows as $row) {
            if ((string) $row->affiliate_id !== $affiliateId) {
                throw new InvalidArgumentException('A payout operation may contain conversions for only one affiliate.');
            }

            if ($row->owner_type !== $first->owner_type || $row->owner_id !== $first->owner_id) {
                throw new InvalidArgumentException('A payout operation may contain conversions for only one owner.');
            }

            if (mb_strtoupper((string) $row->commission_currency) !== $currency) {
                throw new InvalidArgumentException('A payout operation may contain conversions in only one currency.');
            }

            $total += (int) $row->commission_minor;
            $onlyRewardAwards = $onlyRewardAwards && $row->conversion_type === 'reward_award';
        }

        if ($total <= 0) {
            throw new InvalidArgumentException('A payout requires a positive net commission.');
        }

        return new PayoutSelectionRecord($affiliateId, $ownerType, $ownerId, $currency, $total, $rows->count(), $onlyRewardAwards);
    }

    public function scheduled(string $affiliateId, int $availableMinor, string $currency, bool $lockForUpdate, int $connectionIdentity): PayoutAllocation
    {
        $this->assertConnection($connectionIdentity, $lockForUpdate);

        if ($availableMinor <= 0) {
            return new PayoutAllocation([], 0);
        }

        $query = AffiliateConversion::query()->forOwner(includeGlobal: ! OwnerScopeOverride::suppressIncludeGlobal() && OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->where('affiliate_id', $affiliateId)
            ->where('status', ApprovedConversion::value())
            ->whereNull('affiliate_payout_id')
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper($currency)])
            ->where(static fn ($query) => $query->where('commission_minor', '>', 0)->orWhere(static fn ($adjustments) => $adjustments->where('conversion_type', 'adjustment')->where('commission_minor', '<', 0)))
            ->orderByRaw('CASE WHEN commission_minor < 0 THEN 0 ELSE 1 END')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->select(['id', 'commission_minor']);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $conversionIds = [];
        $amountMinor = 0;

        foreach ($query->toBase()->lazy(1000) as $conversion) {
            $commissionMinor = (int) $conversion->commission_minor;

            if ($commissionMinor > $availableMinor - $amountMinor) {
                break;
            }

            $conversionIds[] = (string) $conversion->id;
            $amountMinor += $commissionMinor;
        }

        return $amountMinor > 0 ? new PayoutAllocation($conversionIds, $amountMinor) : new PayoutAllocation([], 0);
    }

    /** @return array<string, string> */
    public function manualOptions(string $affiliateId, ?string $search = null, ?array $selectedIds = null): array
    {
        $query = AffiliateConversion::query()
            ->forOwner()
            ->where('affiliate_id', $affiliateId)
            ->where('status', ApprovedConversion::value())
            ->whereNull('affiliate_payout_id')
            ->where(static fn ($query) => $query->where('commission_minor', '>', 0)->orWhere(static fn ($adjustments) => $adjustments->where('conversion_type', 'adjustment')->where('commission_minor', '<', 0)));

        if ($selectedIds !== null) {
            $query->whereIn('id', $selectedIds);
        } elseif (is_string($search) && mb_trim($search) !== '') {
            $pattern = LikeSearch::contains($search);
            $query->where(function ($nested) use ($pattern): void {
                LikeSearch::whereLike($nested, 'external_reference', $pattern);
                LikeSearch::orWhereLike($nested, 'source_ref', $pattern);
            });
        }

        $conversions = $query
            ->orderByDesc('occurred_at')
            ->limit(50)
            ->get();

        $options = [];

        foreach ($conversions as $conversion) {
            $reference = $conversion->external_reference ?: $conversion->source_ref ?: (string) $conversion->getKey();
            $currency = mb_strtoupper((string) $conversion->commission_currency);
            $amount = MoneyFormatter::decimalFromMinor((int) $conversion->commission_minor, $currency);
            if ($conversion->conversion_type === 'adjustment') {
                $reference .= ' (adjustment)';
            }

            $options[(string) $conversion->getKey()] = sprintf('%s — %s %s', $reference, $amount, $currency);
        }

        return $options;
    }

    /** @param list<string> $conversionIds */
    public function assertManualSelection(array $conversionIds, string $affiliateId): void
    {
        $conversions = AffiliateConversion::query()
            ->forOwner()
            ->whereIn('id', $conversionIds)
            ->get();

        if ($conversions->count() !== count($conversionIds)) {
            throw new InvalidArgumentException('One or more selected conversions are not accessible in the current owner scope.');
        }

        if ((int) $conversions->sum('commission_minor') <= 0) {
            throw new InvalidArgumentException('Selected conversions must total a positive net commission.');
        }

        foreach ($conversions as $conversion) {
            if ((string) $conversion->affiliate_id !== $affiliateId) {
                throw new InvalidArgumentException('Every selected conversion must belong to the selected affiliate.');
            }

            if (! $conversion->status->equals(ApprovedConversion::class) || $conversion->affiliate_payout_id !== null) {
                throw new InvalidArgumentException('Every selected conversion must be approved and unlinked from another payout.');
            }
        }
    }

    private function assertConnection(int $connectionIdentity, bool $requiresTransaction): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || ($requiresTransaction && $connection->transactionLevel() < 1)) {
            throw new LogicException('Payout conversion selection requires the shared accounting connection.');
        }
    }
}
