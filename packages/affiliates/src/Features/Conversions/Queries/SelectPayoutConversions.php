<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutAllocation;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSelection;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutSelectionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionPolicyGate;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Carbon\CarbonImmutable;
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
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $rows = $query->get();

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
        $payerReference = (string) $first->payer_reference;
        $total = 0;
        $onlyRewardAwards = true;
        $policyGate = app(ConversionPolicyGate::class)->withSnapshotsFor($rows);

        foreach ($rows as $row) {
            if ($policyGate->payoutBlockReason($row, CarbonImmutable::now()) !== null) {
                throw new InvalidArgumentException('Conversion is blocked by its accepted policy or maturity hold.');
            }

            if ((string) $row->affiliate_id !== $affiliateId) {
                throw new InvalidArgumentException('A payout operation may contain conversions for only one affiliate.');
            }

            if ($row->owner_type !== $first->owner_type || $row->owner_id !== $first->owner_id) {
                throw new InvalidArgumentException('A payout operation may contain conversions for only one owner.');
            }

            if (mb_strtoupper((string) $row->commission_currency) !== $currency) {
                throw new InvalidArgumentException('A payout operation may contain conversions in only one currency.');
            }

            if ($row->payer_reference !== $payerReference) {
                throw new InvalidArgumentException('A payout operation may contain conversions for only one legal payer.');
            }

            $total += (int) $row->commission_minor;
            $onlyRewardAwards = $onlyRewardAwards && $row->conversion_type === 'reward_award';
        }

        if ($total <= 0) {
            throw new InvalidArgumentException('A payout requires a positive net commission.');
        }

        return new PayoutSelectionRecord($affiliateId, $ownerType, $ownerId, $currency, $total, $rows->count(), $onlyRewardAwards, $payerReference);
    }

    public function scheduled(string $affiliateId, int $availableMinor, string $currency, string $payerReference, bool $lockForUpdate, int $connectionIdentity): PayoutAllocation
    {
        $this->assertConnection($connectionIdentity, $lockForUpdate);

        if ($availableMinor <= 0) {
            return new PayoutAllocation([], 0);
        }

        $query = AffiliateConversion::query()->forOwner(includeGlobal: ! OwnerScopeOverride::suppressIncludeGlobal() && OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->where('affiliate_id', $affiliateId)
            ->where('payer_reference', $payerReference)
            ->where('status', ApprovedConversion::value())
            ->whereNull('affiliate_payout_id')
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper($currency)])
            ->where(static fn ($query) => $query->where('commission_minor', '>', 0)->orWhere(static fn ($adjustments) => $adjustments->where('conversion_type', 'adjustment')->where('commission_minor', '<', 0)))
            ->orderByRaw('CASE WHEN commission_minor < 0 THEN 0 ELSE 1 END')
            ->orderBy('occurred_at')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $conversionIds = [];
        $amountMinor = 0;

        foreach ($query->lazy(1000)->chunk(1000) as $chunk) {
            $policyGate = app(ConversionPolicyGate::class)->withSnapshotsFor($chunk);
            $stop = false;

            foreach ($chunk as $conversion) {
                $commissionMinor = (int) $conversion->commission_minor;

                if ($policyGate->payoutBlockReason($conversion, CarbonImmutable::now()) !== null) {
                    if ($commissionMinor < 0) {
                        return new PayoutAllocation([], 0);
                    }

                    continue;
                }

                if ($commissionMinor > $availableMinor - $amountMinor) {
                    $stop = true;

                    break;
                }

                $conversionIds[] = (string) $conversion->id;
                $amountMinor += $commissionMinor;
            }

            if ($stop) {
                break;
            }
        }

        return $amountMinor > 0 ? new PayoutAllocation($conversionIds, $amountMinor) : new PayoutAllocation([], 0);
    }

    private function assertConnection(int $connectionIdentity, bool $requiresTransaction): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || ($requiresTransaction && $connection->transactionLevel() < 1)) {
            throw new LogicException('Payout conversion selection requires the shared accounting connection.');
        }
    }
}
