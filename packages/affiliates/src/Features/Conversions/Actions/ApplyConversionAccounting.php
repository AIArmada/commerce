<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Events\HoldingShortfallDetected;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Support\PayoutMinimums;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;

final readonly class ApplyConversionAccounting
{
    public function handle(AffiliateConversion $conversion, ?ConversionStatus $previousStatus = null): void
    {
        $connection = $conversion->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ($connection !== (new AffiliateBalance)->getConnection()) {
            throw new LogicException('Conversion accounting requires a shared database connection.');
        }

        $ownerType = $conversion->owner_type;
        $ownerId = $conversion->owner_id === null ? null : (string) $conversion->owner_id;
        $owner = OwnerContext::fromTypeAndId($ownerType, $ownerId);

        $connection->transaction(function () use ($connection, $conversion, $previousStatus, $owner, $ownerType, $ownerId): void {
            OwnerContext::withOwner($owner, function () use ($connection, $conversion, $previousStatus, $owner, $ownerType, $ownerId): void {
                $lockedAffiliate = app(AffiliateProfileReader::class)->lock(
                    $conversion->affiliate_id,
                    spl_object_id($connection),
                    includeGlobal: $owner === null,
                );

                if ($lockedAffiliate === null) {
                    throw new LogicException('Conversion accounting requires an accessible affiliate.');
                }

                if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                    && ($lockedAffiliate->reference->ownerType !== $ownerType
                        || ($lockedAffiliate->reference->ownerId === null ? null : (string) $lockedAffiliate->reference->ownerId) !== $ownerId)) {
                    throw new LogicException('Conversion accounting owner does not match the affiliate.');
                }

                $snapshot = AffiliateConversion::query()
                    ->whereKey($conversion->getKey())
                    ->firstOrFail();
                $currency = mb_strtoupper((string) ($snapshot->commission_currency ?: $lockedAffiliate->currency ?: config('affiliates.currency.default', 'MYR')));

                $payer = $snapshot->payer_reference;
                $balance = AffiliateBalance::query()->where('affiliate_id', $lockedAffiliate->reference->id)->where('payer_reference', $payer)->where('currency', $currency)->lockForUpdate()->first()
                    ?? self::createBalance($lockedAffiliate->reference->id, $currency, $payer);

                $lockedConversion = AffiliateConversion::query()
                    ->whereKey($conversion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedCurrency = mb_strtoupper((string) ($lockedConversion->commission_currency ?: $lockedAffiliate->currency ?: config('affiliates.currency.default', 'MYR')));

                if ($lockedConversion->owner_type !== $ownerType
                    || ($lockedConversion->owner_id === null ? null : (string) $lockedConversion->owner_id) !== $ownerId
                    || $lockedConversion->affiliate_id !== $lockedAffiliate->reference->id
                    || $lockedCurrency !== $currency
                    || $lockedConversion->payer_reference !== $payer) {
                    throw new LogicException('Conversion accounting owner changed while locking.');
                }

                if ($previousStatus === null) {
                    $this->applyCreationAccounting($lockedConversion, $balance);
                } else {
                    $this->applyTransitionAccounting($lockedConversion, $balance, $previousStatus);
                }
            });
        });
    }

    public function applyAdjustment(AffiliateConversion $adjustment, AffiliateConversion $original): void
    {
        if ($adjustment->conversion_type !== 'adjustment'
            || $adjustment->parent_conversion_id !== (string) $original->getKey()
            || $adjustment->affiliate_id !== $original->affiliate_id
            || $adjustment->commission_currency !== $original->commission_currency
            || $adjustment->payer_reference !== $original->payer_reference
            || $adjustment->owner_id !== $original->owner_id
            || $adjustment->owner_type !== $original->owner_type) {
            throw new LogicException('Adjustment accounting requires the original posting identity.');
        }

        $this->handle($adjustment);
    }

    private function applySignedAdjustment(AffiliateConversion $adjustment, AffiliateBalance $balance): void
    {
        $delta = (int) $adjustment->commission_minor;
        $status = $this->resolveStatus($adjustment);

        if ($status->equals(PendingConversion::class) || $status->equals(QualifiedConversion::class)) {
            if ((int) $balance->holding_minor + $delta < 0) {
                throw new LogicException('Adjustment would overdraw the holding balance.');
            }

            $this->assertWritten($balance->increment('holding_minor', $delta));
            $this->assertWritten($adjustment->forceFill(['held_minor' => $delta])->save());
        } elseif ($status->equals(ApprovedConversion::class)) {
            $this->assertWritten($balance->increment('available_minor', $delta));
        } else {
            throw new LogicException('Invalid status for adjustment accounting.');
        }

        $this->assertWritten($balance->forceFill([
            'lifetime_earnings_minor' => max(0, (int) $balance->lifetime_earnings_minor + $delta),
        ])->save());
    }

    /**
     * Adjustments are immutable signed rows, but holding transitions operate
     * on the root and its companions atomically. Paid rows retain their
     * original payout linkage and amount for historical payout integrity.
     *
     * @param  Collection<int, AffiliateConversion>  $children
     */
    private function transitionAdjustedRoot(AffiliateConversion $root, AffiliateBalance $balance, ConversionStatus $previous, Collection $children): void
    {
        $target = $this->resolveStatus($root);
        $terminal = $target->equals(RejectedConversion::class) || $target->equals(ReversedConversion::class);
        $holding = $previous->equals(PendingConversion::class) || $previous->equals(QualifiedConversion::class);
        $terminalTimestamps = match (true) {
            $target->equals(RejectedConversion::class) => ['rejected_at' => $root->rejected_at],
            $target->equals(ReversedConversion::class) => ['reversed_at' => $root->reversed_at],
            default => [],
        };

        if ($holding) {
            $held = (int) $root->held_minor + (int) $children->sum('held_minor');
            $net = (int) $root->commission_minor + (int) $children->sum('commission_minor');

            if ($held < 0 || $net < 0 || $held > (int) $balance->holding_minor) {
                throw new LogicException('Adjusted conversion holding totals are inconsistent.');
            }

            if ($target->equals(ApprovedConversion::class)) {
                $this->assertWritten($balance->decrement('holding_minor', $held));
                $this->assertWritten($balance->increment('available_minor', $net));
                $this->assertWritten($balance->forceFill(['lifetime_earnings_minor' => max(0, (int) $balance->lifetime_earnings_minor + $net - $held)])->save());
            } elseif ($terminal) {
                $this->assertWritten($balance->decrement('holding_minor', $held));
                $this->assertWritten($balance->forceFill(['lifetime_earnings_minor' => max(0, (int) $balance->lifetime_earnings_minor - $held)])->save());
            }

            foreach ($children as $child) {
                if ($child->payer_reference !== $root->payer_reference) {
                    throw new LogicException('Adjustment payer differs from the original obligation.');
                }

                $child->assertNotReservedByOpenPayout();
                $this->assertWritten($child->forceFill([
                    'status' => $target::class,
                    'held_minor' => $target->equals(QualifiedConversion::class) ? $child->held_minor : 0,
                    ...$terminalTimestamps,
                ])->save());
            }

            if ($target->equals(QualifiedConversion::class) === false) {
                $this->assertWritten($root->forceFill(['held_minor' => 0])->save());
            }

            return;
        }

        if ($terminal) {
            $net = (int) $root->commission_minor;

            foreach ($children as $child) {
                $child->assertNotReservedByOpenPayout();
                $net += (int) $child->commission_minor;

                if (! $child->status->equals(PaidConversion::class)) {
                    $this->assertWritten($child->forceFill(['status' => $target::class, 'held_minor' => 0, ...$terminalTimestamps])->save());
                }
            }

            $this->assertWritten($balance->decrement('available_minor', $net));
            $this->assertWritten($balance->forceFill(['lifetime_earnings_minor' => max(0, (int) $balance->lifetime_earnings_minor - $net)])->save());

            return;
        }

        if ($target->equals(PaidConversion::class) && $root->affiliate_payout_id === null) {
            $net = (int) $root->commission_minor;

            foreach ($children as $child) {
                if ($child->status->equals(ApprovedConversion::class) === false) {
                    continue;
                }

                $child->assertNotReservedByOpenPayout();
                $net += (int) $child->commission_minor;
                $this->assertWritten($child->update(['status' => PaidConversion::class]));
            }

            if ($net < 0 || (int) $balance->available_minor < $net) {
                throw new InvalidArgumentException('Adjusted conversion exceeds available payout funds.');
            }

            $this->assertWritten($balance->decrement('available_minor', $net));
        }
    }

    private function addToHolding(AffiliateBalance $balance, int $amountMinor): void
    {
        $this->assertWritten($balance->increment('holding_minor', $amountMinor));
        $this->assertWritten($balance->increment('lifetime_earnings_minor', $amountMinor));
    }

    private function releaseFromHolding(AffiliateBalance $balance, int $amountMinor): void
    {
        $releaseAmount = min(max(0, $amountMinor), max(0, $balance->holding_minor));
        $this->assertWritten($balance->decrement('holding_minor', $releaseAmount));
        $this->assertWritten($balance->increment('available_minor', $releaseAmount));
    }

    private function deductFromAvailable(AffiliateBalance $balance, int $amountMinor): void
    {
        $deductAmount = min(max(0, $amountMinor), max(0, $balance->available_minor));
        $this->assertWritten($balance->decrement('available_minor', $deductAmount));
    }

    private function voidFromHolding(AffiliateBalance $balance, int $amountMinor): void
    {
        $voidAmount = min(max(0, $amountMinor), max(0, $balance->holding_minor));
        $this->assertWritten($balance->decrement('holding_minor', $voidAmount));
        $this->assertWritten($balance->decrement('lifetime_earnings_minor', min(max(0, $amountMinor), max(0, $balance->lifetime_earnings_minor))));
    }

    private function voidFromAvailable(AffiliateBalance $balance, int $amountMinor): void
    {
        $voidAmount = min(max(0, $amountMinor), max(0, $balance->available_minor));
        $this->assertWritten($balance->decrement('available_minor', $voidAmount));
        $this->assertWritten($balance->decrement('lifetime_earnings_minor', min(max(0, $amountMinor), max(0, $balance->lifetime_earnings_minor))));
    }

    private function clawbackFromAvailable(AffiliateBalance $balance, int $amountMinor): void
    {
        $amountMinor = max(0, $amountMinor);

        $this->assertWritten($balance->decrement('available_minor', $amountMinor));
        $this->assertWritten($balance->decrement('lifetime_earnings_minor', min($amountMinor, max(0, $balance->lifetime_earnings_minor))));
    }

    private function applyCreationAccounting(AffiliateConversion $conversion, AffiliateBalance $balance): void
    {
        if ($conversion->conversion_type === 'adjustment') {
            $this->applySignedAdjustment($conversion, $balance);

            return;
        }

        $status = $this->resolveStatus($conversion);

        if ($status->equals(ApprovedConversion::class)) {
            $this->assertWritten($balance->increment('available_minor', $conversion->commission_minor));
            $this->assertWritten($balance->increment('lifetime_earnings_minor', $conversion->commission_minor));

            return;
        }

        if ($status->equals(PendingConversion::class) || $status->equals(QualifiedConversion::class)) {
            $this->addToHolding($balance, $conversion->commission_minor);
            $this->assertWritten($conversion->forceFill(['held_minor' => (int) $conversion->commission_minor])->save());

            return;
        }

        if ($status->equals(PaidConversion::class)) {
            $this->assertWritten($balance->increment('lifetime_earnings_minor', $conversion->commission_minor));
        }
    }

    private function applyTransitionAccounting(AffiliateConversion $conversion, AffiliateBalance $balance, ConversionStatus $previousStatus): void
    {
        if ($conversion->conversion_type === 'adjustment') {
            throw new InvalidArgumentException('Adjustment status is controlled by the original conversion.');
        }

        if ($conversion->parent_conversion_id === null) {
            $children = AffiliateConversion::query()
                ->where('parent_conversion_id', $conversion->getKey())
                ->where('conversion_type', 'adjustment')
                ->whereIn('status', [PendingConversion::value(), QualifiedConversion::value(), ApprovedConversion::value(), PaidConversion::value()])
                ->lockForUpdate()->get();

            if ($children->isNotEmpty()) {
                if ($children->contains(static fn (AffiliateConversion $child): bool => $child->payer_reference !== $conversion->payer_reference
                    || $child->affiliate_id !== $conversion->affiliate_id
                    || $child->commission_currency !== $conversion->commission_currency
                    || $child->owner_type !== $conversion->owner_type
                    || $child->owner_id !== $conversion->owner_id)) {
                    throw new LogicException('Adjustment payer differs from the original obligation.');
                }

                $this->transitionAdjustedRoot($conversion, $balance, $previousStatus, $children);

                return;
            }
        }

        $newStatus = $this->resolveStatus($conversion);

        if ($previousStatus->equals(QualifiedConversion::class) || $previousStatus->equals(PendingConversion::class)) {
            if ($newStatus->equals(ApprovedConversion::class)) {
                $heldMinor = (int) $conversion->held_minor;
                $commissionMinor = (int) $conversion->commission_minor;
                $releaseMinor = min($heldMinor, $commissionMinor);

                $holdingBeforeRelease = (int) $balance->holding_minor;
                $this->releaseFromHolding($balance, $releaseMinor);
                $releasedActual = $holdingBeforeRelease - (int) $balance->holding_minor;

                if ($releasedActual < $releaseMinor) {
                    $this->reportHoldingShortfall($conversion, 'release', $releaseMinor, $releasedActual);
                }

                $excessMinor = $heldMinor - $releaseMinor;

                if ($excessMinor > 0) {
                    $holdingBeforeVoid = (int) $balance->holding_minor;
                    $this->voidFromHolding($balance, $excessMinor);
                    $voidedActual = $holdingBeforeVoid - (int) $balance->holding_minor;

                    if ($voidedActual < $excessMinor) {
                        $this->reportHoldingShortfall($conversion, 'void', $excessMinor, $voidedActual);
                    }
                }

                $remainingMinor = $commissionMinor - $releasedActual;

                if ($remainingMinor > 0) {
                    $this->assertWritten($balance->increment('available_minor', $remainingMinor));
                }

                $lifetimeCatchUp = $commissionMinor - $heldMinor;

                if ($lifetimeCatchUp > 0) {
                    $this->assertWritten($balance->increment('lifetime_earnings_minor', $lifetimeCatchUp));
                }

                $this->assertWritten($conversion->forceFill(['held_minor' => 0])->save());
            }

            if ($newStatus->equals(RejectedConversion::class)) {
                $this->voidRecordedHold($conversion, $balance);
            }

            if ($newStatus->equals(ReversedConversion::class)) {
                $this->voidRecordedHold($conversion, $balance);
            }
        }

        if ($previousStatus->equals(ApprovedConversion::class) && $newStatus->equals(RejectedConversion::class)) {
            $this->voidFromAvailable($balance, $conversion->commission_minor);
        }

        if ($previousStatus->equals(ApprovedConversion::class) && $newStatus->equals(ReversedConversion::class)) {
            $this->voidFromAvailable($balance, $conversion->commission_minor);
        }

        if ($previousStatus->equals(PaidConversion::class) && $newStatus->equals(ReversedConversion::class)) {
            $this->clawbackFromAvailable($balance, $conversion->commission_minor);
        }

        if ($newStatus->equals(PaidConversion::class) && $conversion->affiliate_payout_id === null) {
            $this->deductFromAvailable($balance, $conversion->commission_minor);
        }
    }

    private function voidRecordedHold(AffiliateConversion $conversion, AffiliateBalance $balance): void
    {
        $heldMinor = (int) $conversion->held_minor;
        $holdingBefore = (int) $balance->holding_minor;
        $this->voidFromHolding($balance, $heldMinor);
        $voidedActual = $holdingBefore - (int) $balance->holding_minor;

        if ($voidedActual < $heldMinor) {
            $this->reportHoldingShortfall($conversion, 'void', $heldMinor, $voidedActual);
        }

        $this->assertWritten($conversion->forceFill(['held_minor' => 0])->save());
    }

    private function reportHoldingShortfall(AffiliateConversion $conversion, string $operation, int $requestedMinor, int $appliedMinor): void
    {
        Log::warning('affiliate.holding_shortfall', [
            'conversion_id' => $conversion->getKey(),
            'affiliate_id' => $conversion->affiliate_id,
            'currency' => $conversion->commission_currency,
            'operation' => $operation,
            'requested_minor' => $requestedMinor,
            'applied_minor' => $appliedMinor,
        ]);

        HoldingShortfallDetected::dispatch((string) $conversion->getKey(), (string) $conversion->affiliate_id, $conversion->commission_currency, $operation, $requestedMinor, $appliedMinor);
    }

    private function assertWritten(int | bool $written): void
    {
        if ($written !== 1 && $written !== true) {
            throw new LogicException('Conversion accounting persistence was cancelled.');
        }
    }

    private function resolveStatus(AffiliateConversion $conversion): ConversionStatus
    {
        return ConversionStatus::fromString($conversion->status, $conversion);
    }

    private static function createBalance(string $affiliateId, string $currency, string $payer): AffiliateBalance
    {
        $connection = (new AffiliateBalance)->getConnection();

        try {
            return $connection->transaction(static function () use ($affiliateId, $currency, $payer): AffiliateBalance {
                $balance = new AffiliateBalance([
                    'affiliate_id' => $affiliateId,
                    'payer_reference' => $payer,
                    'available_minor' => 0,
                    'holding_minor' => 0,
                    'lifetime_earnings_minor' => 0,
                    'minimum_payout_minor' => PayoutMinimums::forCurrency($currency),
                    'currency' => $currency,
                ]);

                if (! $balance->save()) {
                    throw new LogicException('Conversion balance creation was cancelled.');
                }

                return $balance;
            }, 1);
        } catch (QueryException $exception) {
            // Concurrent first conversion in this currency: the unique
            // (affiliate_id, payer_reference, currency) row already exists, so reuse it.
            // The nested savepoint keeps the caller's outer transaction
            // usable on PostgreSQL after the unique violation.
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                throw $exception;
            }

            return AffiliateBalance::query()->where('affiliate_id', $affiliateId)->where('payer_reference', $payer)->where('currency', $currency)->lockForUpdate()->firstOrFail();
        }
    }
}
