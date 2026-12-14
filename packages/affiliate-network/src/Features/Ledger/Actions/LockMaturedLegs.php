<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Events\ConversionLocked;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class LockMaturedLegs
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly Fulfillment $fulfillment,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
        private readonly ResolveLegOwnerQuery $owners,
    ) {}

    /**
     * @return list<string>
     */
    public function execute(?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::now();

        if ($asOf->isFuture()) {
            throw new InvalidArgumentException('Maturity cutoff cannot be in the future.');
        }

        $ids = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('status', LegStatus::Pending)
            ->whereNull('parent_leg_id')
            ->whereNotNull('locks_at')
            ->where('locks_at', '<=', $asOf)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $locked = [];

        foreach ($ids as $id) {
            $result = $this->lockOne($id, $asOf);

            if ($result !== null) {
                $locked[] = $result;
            }
        }

        return $locked;
    }

    private function lockOne(string $legId, CarbonImmutable $asOf): ?string
    {
        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->first();

        if (! $preview instanceof NetworkConversionLeg) {
            return null;
        }

        $owner = $this->owners->forLeg($preview);

        return OwnerContext::withOwner($owner, fn (): ?string => $this->lockInOwnerContext($legId, $asOf));
    }

    private function lockInOwnerContext(string $legId, CarbonImmutable $asOf): ?string
    {
        $snapshot = (new NetworkConversionLeg)->getConnection()->transaction(function () use ($legId, $asOf): ?NetworkLegSnapshot {
            $leg = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->where('status', LegStatus::Pending)
                ->whereNull('parent_leg_id')
                ->whereNotNull('locks_at')
                ->where('locks_at', '<=', $asOf)
                ->lockForUpdate()
                ->first();

            if (! $leg instanceof NetworkConversionLeg) {
                return null;
            }

            if (! $leg->forceFill([
                'status' => LegStatus::Posted,
                'locked_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new LogicException('Conversion maturity write was cancelled.');
            }

            NetworkConversionLeg::query()->withoutGlobalScopes()
                ->where('parent_leg_id', $leg->getKey())
                ->where('status', LegStatus::Pending)
                ->update(['status' => LegStatus::Posted->value, 'locked_at' => $leg->locked_at]);

            return $leg->toSnapshot();
        });

        if ($snapshot === null) {
            return null;
        }

        $this->fulfillIfEligible($snapshot->id);

        $fresh = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($snapshot->id)->first();
        $finalSnapshot = $fresh instanceof NetworkConversionLeg ? $fresh->toSnapshot() : $snapshot;

        event(new ConversionLocked($finalSnapshot));

        return $snapshot->id;
    }

    private function fulfillIfEligible(string $legId): void
    {
        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($legId)->first();

        if (! $leg instanceof NetworkConversionLeg || ! $this->fulfillment->fulfillsAutomatically($leg->payout_operator)) {
            return;
        }

        $site = $leg->site_id === null ? null : $this->sites->findByIdUnscoped((string) $leg->site_id);

        if ($site === null || ! $site->isVerified() || $site->requireSettledForPayout) {
            return;
        }

        $this->fulfillConversionLeg->execute($legId);
    }
}
