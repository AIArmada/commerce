<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Portal\EntryPoints\Filament\Concerns;

use AIArmada\Affiliates\Enums\ConversionStatus as ConversionStatusEnum;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Identity\Api\PortalActorAffiliateReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Support\ConversionCountProjection;
use AIArmada\FilamentAffiliates\Support\RankLabelProjection;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

trait InteractsWithAffiliate
{
    protected ?Model $affiliate = null;

    public function getAffiliate(): ?Model
    {
        if ($this->affiliate !== null) {
            return $this->affiliate;
        }

        $user = auth()->user();

        if (! $user) {
            return null;
        }

        $actorType = $user->getMorphClass();
        $actorId = (string) $user->getKey();

        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        $resolve = function () use ($affiliateClass, $actorType, $actorId): ?Model {
            $affiliateId = app(PortalActorAffiliateReader::class)->affiliateIdForActor($actorType, $actorId);

            if ($affiliateId === null) {
                return null;
            }

            return OwnerUiScope::apply($affiliateClass::query(), includeGlobal: false)->whereKey($affiliateId)->first();
        };

        $owner = OwnerScopeConfigFactory::forModelClass($affiliateClass)->enabled
            ? OwnerUiScope::resolveOwner($affiliateClass)
            : $user;

        $this->affiliate = OwnerContext::withOwner($owner, $resolve);

        return $this->affiliate;
    }

    public function hasAffiliate(): bool
    {
        return $this->getAffiliate() !== null;
    }

    /**
     * Get conversions for the affiliate.
     *
     * @return Collection<int, Model>
     */
    public function getConversions(int $limit = 10): Collection
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return new Collection;
        }

        /** @var class-string<Model> $conversionClass */
        $conversionClass = app(ConversionAdministration::class)->conversionModelClass();

        return OwnerUiScope::apply($conversionClass::query(), includeGlobal: true)->where('affiliate_id', $affiliate->getKey())
            ->orderByDesc('occurred_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Get payouts for the affiliate.
     *
     * @return Collection<int, Model>
     */
    public function getPayouts(int $limit = 10): Collection
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return new Collection;
        }

        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        return OwnerUiScope::apply($payoutClass::query(), includeGlobal: false)->where('payee_type', $affiliate->getMorphClass())->where('payee_id', $affiliate->getKey())
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Get total earnings for the affiliate, keyed by currency code.
     *
     * @return array<string, int>
     */
    public function getTotalEarnings(): array
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return [];
        }

        return $this->sumConversionsByCurrency(
            $affiliate,
            [ConversionStatusEnum::Approved->value, ConversionStatusEnum::Paid->value],
        );
    }

    /**
     * @return array<string, int>
     */
    public function getAvailableEarnings(): array
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return [];
        }

        $map = [];

        foreach (app(BalanceReader::class)->forAffiliate((string) $affiliate->getKey()) as $balance) {
            $code = mb_strtoupper((string) $balance->currency);
            $map[$code] = ($map[$code] ?? 0) + (int) $balance->availableMinor;
        }

        ksort($map);

        return $map;
    }

    /**
     * Get pending earnings for the affiliate, keyed by currency code.
     *
     * @return array<string, int>
     */
    public function getPendingEarnings(): array
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return [];
        }

        return $this->sumConversionsByCurrency($affiliate, [ConversionStatusEnum::Pending->value]);
    }

    /**
     * @param  array<int, string>  $statuses
     * @return array<string, int>
     */
    private function sumConversionsByCurrency(Model $affiliate, array $statuses): array
    {
        $map = [];
        $affiliateCurrency = $affiliate->getAttribute('currency');
        $fallback = mb_strtoupper((string) (is_string($affiliateCurrency) && $affiliateCurrency !== '' ? $affiliateCurrency : config('affiliates.currency.default', 'MYR')));

        foreach (app(ConversionStatisticsReader::class)->totals(
            (string) $affiliate->getKey(),
            $fallback,
            spl_object_id($affiliate->getConnection()),
            statuses: array_values($statuses),
        ) as $row) {
            $map[$row->currency] = $row->commissionMinor;
        }

        return $map;
    }

    public function getTotalClicks(): int
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return 0;
        }

        return app(AttributionReportingReader::class)->count((string) $affiliate->getKey());
    }

    public function getTotalConversions(): int
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return 0;
        }

        return app(ConversionStatisticsReader::class)->count([(string) $affiliate->getKey()], spl_object_id($affiliate->getConnection()));
    }

    /**
     * Get vouchers linked to the affiliate.
     *
     * @return Collection<int, Model>
     */
    public function getVouchers(int $limit = 10): Collection
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate || ! interface_exists(LifecycleApi::class)) {
            return new Collection;
        }

        /** @var class-string<Model> $voucherClass */
        $voucherClass = app(LifecycleApi::class)->voucherModelClass();

        $config = OwnerScopeConfigFactory::forModelClass($voucherClass);
        $affiliateConfig = OwnerScopeConfigFactory::forModelClass($affiliate::class);

        return $voucherClass::query()
            ->where('affiliate_id', (string) $affiliate->getKey())
            ->when($config->enabled, fn (Builder $query): Builder => $query
                ->where($config->ownerTypeColumn, $affiliate->getAttribute($affiliateConfig->ownerTypeColumn))
                ->where($config->ownerIdColumn, $affiliate->getAttribute($affiliateConfig->ownerIdColumn)))
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->limit(max(0, min($limit, 100)))
            ->get();
    }

    /**
     * Get direct downlines (children) for the affiliate.
     *
     * @return Collection<int, Model>
     */
    public function getDownlines(int $limit = 50): Collection
    {
        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return new Collection;
        }

        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        return $affiliateClass::query()
            ->where('parent_affiliate_id', $affiliate->getKey())
            ->addSelect(['rank_name' => RankLabelProjection::query()])
            ->addSelect(['conversions_count' => ConversionCountProjection::query()])
            ->orderBy('created_at', 'desc')
            ->limit(max(1, $limit))
            ->get();
    }

    public function formatAmount(int $amount, ?string $currency = null): string
    {
        $affiliate = $this->getAffiliate();
        $affiliateCurrency = $affiliate?->getAttribute('currency');
        $currency = $currency ?? (is_string($affiliateCurrency) ? $affiliateCurrency : null) ?? config('affiliates.currency.default', 'MYR');

        $zeroDecimalCurrencies = ['JPY', 'KRW', 'VND', 'IDR', 'CLP', 'PYG', 'UGX', 'RWF'];
        $decimals = in_array(mb_strtoupper($currency), $zeroDecimalCurrencies, true) ? 0 : 2;

        return mb_strtoupper($currency) . ' ' . MoneyFormatter::decimalFromMinor($amount, $currency, $decimals);
    }

    /**
     * Format a per-currency breakdown for display.
     *
     * @param  array<string, int>  $amountsByCurrency
     */
    public function formatBreakdown(array $amountsByCurrency): string
    {
        ksort($amountsByCurrency);

        $parts = [];

        foreach ($amountsByCurrency as $currency => $amount) {
            if ((int) $amount === 0) {
                continue;
            }

            $parts[] = $this->formatAmount((int) $amount, (string) $currency);
        }

        return $parts === [] ? $this->formatAmount(0) : implode(' · ', $parts);
    }
}
