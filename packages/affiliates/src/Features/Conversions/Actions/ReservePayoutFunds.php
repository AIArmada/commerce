<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutReservation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionPolicyGate;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final readonly class ReservePayoutFunds implements PayoutReservation
{
    public function reserve(string $balanceId, string $affiliateId, string $payoutId, string $currency, string $payerReference, int $amountMinor, int $sequence, array $conversionIds): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if ($connection !== (new AffiliateBalance)->getConnection() || $connection->transactionLevel() < 1) {
            throw new LogicException('Payout funds must be reserved inside the shared accounting transaction.');
        }

        if ($amountMinor <= 0 || $conversionIds === [] || count($conversionIds) !== count(array_unique($conversionIds))) {
            throw new InvalidArgumentException('Payout reservation requires unique funded conversions.');
        }

        $balance = AffiliateBalance::query()->whereKey($balanceId)
            ->where('affiliate_id', $affiliateId)
            ->where('currency', $currency)
            ->where('payer_reference', $payerReference)
            ->lockForUpdate()
            ->firstOrFail();

        if ($balance->available_minor < $amountMinor || $sequence !== $balance->payout_sequence + 1) {
            throw new InvalidArgumentException('Payout reservation no longer matches the available balance.');
        }

        $linkedMinor = 0;

        foreach (array_chunk($conversionIds, 500) as $ids) {
            $query = AffiliateConversion::query()->forOwner()
                ->where('affiliate_id', $affiliateId)
                ->where('payer_reference', $payerReference)
                ->whereIn('id', $ids)
                ->whereRaw('UPPER(commission_currency) = ?', [$currency])
                ->where('status', ApprovedConversion::value())
                ->where(static fn ($query) => $query->where('commission_minor', '>', 0)->orWhere(static fn ($adjustments) => $adjustments->where('conversion_type', 'adjustment')->where('commission_minor', '<', 0)));

            $selected = (clone $query)->whereNull('affiliate_payout_id')->orderBy('id')->lockForUpdate()->get();
            $policyGate = app(ConversionPolicyGate::class)->withSnapshotsFor($selected);

            foreach ($selected as $conversion) {
                if ($policyGate->payoutBlockReason($conversion, CarbonImmutable::now(), lockRoot: true) !== null) {
                    throw new InvalidArgumentException('Conversion is blocked by its accepted policy or maturity hold.');
                }
            }

            $linked = (clone $query)->whereNull('affiliate_payout_id')->update(['affiliate_payout_id' => $payoutId]);

            if ($linked !== count($ids)) {
                throw new InvalidArgumentException('A selected conversion is no longer available for payout.');
            }

            $linkedMinor += (int) $query->where('affiliate_payout_id', $payoutId)->sum('commission_minor');
        }

        if ($linkedMinor !== $amountMinor) {
            throw new InvalidArgumentException('Payout reservation does not match the linked commission amount.');
        }

        if (! $balance->forceFill([
            'available_minor' => $balance->available_minor - $amountMinor,
            'payout_sequence' => $sequence,
        ])->save()) {
            throw new LogicException('Payout balance reservation was cancelled.');
        }
    }
}
