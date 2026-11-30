<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class GenerateMerchantStatement
{
    public function __construct(
        private readonly SitesApi $sites,
    ) {}

    public function execute(string $siteId, string $currency, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): MerchantStatement
    {
        $site = $this->sites->findByIdUnscoped($siteId);
        if ($site === null) {
            throw new InvalidArgumentException('Merchant statement site does not exist.');
        }

        if (config('affiliate-network.owner.enabled', false)) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($site->ownerType !== $owner?->getMorphClass()
                || $site->ownerId !== ($owner === null ? null : (string) $owner->getKey())) {
                throw new AuthorizationException('Merchant statement site belongs to a different owner.');
            }
        }

        $ownerAttributes = ['owner_type' => $site->ownerType, 'owner_id' => $site->ownerId];

        $generate = function () use ($siteId, $currency, $periodStart, $periodEnd, $ownerAttributes): MerchantStatement {
            return DB::transaction(function () use ($siteId, $currency, $periodStart, $periodEnd, $ownerAttributes): MerchantStatement {
                $currency = mb_strtoupper($currency);

                $legs = NetworkConversionLeg::query()
                    ->withoutGlobalScopes()
                    ->where('site_id', $siteId)
                    ->where('commission_currency', $currency)
                    ->where('status', LegStatus::Posted)
                    ->whereNull('statement_id')
                    ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
                    ->whereBetween('occurred_at', [$periodStart, $periodEnd])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->toBase()
                    ->get(['id', 'parent_leg_id', 'revenue_minor', 'commission_minor', 'fee_minor', 'payout_minor']);

                $statement = MerchantStatement::create($ownerAttributes + [
                    'site_id' => $siteId,
                    'statement_number' => $this->statementNumber($siteId, $periodEnd),
                    'status' => SettlementStatus::Draft,
                    'currency' => $currency,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'leg_count' => $legs->whereNull('parent_leg_id')->count(),
                    'gross_revenue_minor' => (int) $legs->sum('revenue_minor'),
                    'commission_minor' => (int) $legs->sum('commission_minor'),
                    'fee_minor' => (int) $legs->sum('fee_minor'),
                    'payout_minor' => (int) $legs->sum('payout_minor'),
                ]);

                foreach ($legs->chunk(500) as $chunk) {
                    NetworkConversionLeg::query()
                        ->withoutGlobalScopes()
                        ->whereIn('id', $chunk->pluck('id')->all())
                        ->update(['statement_id' => $statement->getKey()]);
                }

                return $statement->refresh();
            });
        };

        return $generate();
    }

    private function statementNumber(string $siteId, CarbonImmutable $periodEnd): string
    {
        $base = sprintf('MS-%s-%s', mb_substr($siteId, 0, 8), $periodEnd->format('Ym'));
        $candidate = $base;
        $suffix = 1;

        $used = MerchantStatement::query()
            ->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('statement_number', $base)->orWhere('statement_number', 'like', $base . '-%'))
            ->pluck('statement_number')
            ->flip();

        while ($used->has($candidate)) {
            $suffix++;
            $candidate = $base . '-' . $suffix;
        }

        return $candidate;
    }
}
