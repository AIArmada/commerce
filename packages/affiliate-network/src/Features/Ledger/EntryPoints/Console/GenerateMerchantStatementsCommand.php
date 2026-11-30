<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

final class GenerateMerchantStatementsCommand extends Command
{
    protected $signature = 'affiliate-network:generate-statements
                            {--period-start= : Period start (defaults to the start of last month)}
                            {--period-end= : Period end (defaults to the end of last month)}
                            {--issue : Issue draft statements immediately}';

    protected $description = 'Generate merchant statements from posted conversion legs';

    public function handle(GenerateMerchantStatement $generate, IssueMerchantStatement $issue): int
    {
        $siteModel = config('affiliate-network.models.site');

        if (! is_string($siteModel) || ! class_exists($siteModel) || ! is_subclass_of($siteModel, Model::class)) {
            $this->error('Affiliate site model is not configured.');

            return self::FAILURE;
        }

        $periodStart = $this->resolveDate('period-start') ?? CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();
        $periodEnd = $this->resolveDate('period-end') ?? $periodStart->endOfMonth();

        $runner = new OwnerBatchRunner($siteModel, [
            'enabled' => 'affiliate-network.owner.enabled',
            'include_global' => 'affiliate-network.owner.include_global',
        ]);

        $created = $runner->run(function () use ($generate, $issue, $periodStart, $periodEnd): int {
            $groups = OwnerScopeOverride::withoutIncludeGlobal(fn () => NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereHas('site')
                ->whereNotNull('site_id')
                ->where('status', LegStatus::Posted)
                ->whereNull('statement_id')
                ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
                ->whereBetween('occurred_at', [$periodStart, $periodEnd])
                ->select(['site_id', 'commission_currency'])
                ->distinct()
                ->orderBy('site_id')
                ->orderBy('commission_currency')
                ->toBase());

            $created = 0;

            $lastSiteId = null;
            $lastCurrency = null;

            while (true) {
                $page = clone $groups;

                if ($lastSiteId !== null) {
                    $page->where(function ($query) use ($lastSiteId, $lastCurrency): void {
                        $query->where('site_id', '>', $lastSiteId)
                            ->orWhere(fn ($sameSite) => $sameSite->where('site_id', $lastSiteId)->where('commission_currency', '>', $lastCurrency));
                    });
                }

                $batch = $page->limit(500)->get();

                foreach ($batch as $group) {
                    $lastSiteId = (string) $group->site_id;
                    $lastCurrency = (string) $group->commission_currency;
                    $statement = $generate->execute($lastSiteId, $lastCurrency, $periodStart, $periodEnd);
                    $created++;

                    if ((bool) $this->option('issue')) {
                        $issue->execute((string) $statement->getKey());
                    }
                }

                if ($batch->count() < 500) {
                    break;
                }
            }

            return $created;
        });

        $this->info('Statements generated: ' . (int) $created);

        return self::SUCCESS;
    }

    private function resolveDate(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
