<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEligibilityReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final readonly class ProgramEligibilityQuery implements ProgramEligibilityReader
{
    public function __construct(private TrackingLinkReader $volumes) {}

    public function canJoin(string $affiliateId, string $programId): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $affiliate = app(AffiliateProfileReader::class)->find($affiliateId, spl_object_id((new AffiliateProgramMembership)->getConnection()));
        $program = AffiliateProgram::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->find($programId);

        if ($affiliate === null || $program === null || AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliateId)->where('program_id', $programId)->exists()) {
            return false;
        }

        return $this->eligibleIds($affiliate, [$program]) !== [];
    }

    /**
     * Evaluate programs whose membership absence has already been checked by the caller.
     *
     * @param  iterable<AffiliateProgram>  $programs
     * @return list<string>
     */
    public function eligibleIds(AffiliateProfile $affiliate, iterable $programs, bool $invited = false): array
    {
        $connection = (new AffiliateProgramMembership)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ((new AffiliateProgram)->getConnection() !== $connection || (new AffiliateProgramMembership)->getConnection() !== $connection) {
            throw new LogicException('Program eligibility requires a shared database connection.');
        }

        $affiliateId = $affiliate->reference->id;
        $fallbackCurrency = $affiliate->currency !== null && mb_trim($affiliate->currency) !== ''
            ? mb_strtoupper(mb_trim($affiliate->currency))
            : RevenueVolume::default();
        $eligible = [];
        $asOf = CarbonImmutable::now();
        $unassociatedVolume = null;

        foreach ($programs as $program) {
            if ($invited ? ! $program->isActive() : ! $program->isOpen()) {
                continue;
            }

            $rules = $program->eligibility_rules ?? [];

            if (isset($rules['required_status']) && $affiliate->status !== $rules['required_status']) {
                continue;
            }

            $requiresCount = isset($rules['min_conversions']);
            $requiresRevenue = isset($rules['min_revenue']);

            if ($requiresCount || $requiresRevenue) {
                try {
                    $volume = $this->volumes->programVolume(
                        $affiliateId,
                        (string) $program->getKey(),
                        $fallbackCurrency,
                        approvedOnly: true,
                        until: $asOf,
                    );
                    $unassociatedVolume ??= $this->unassociatedVolume($affiliateId, $fallbackCurrency, $asOf);
                    $count = $volume->count + $unassociatedVolume['count'];
                    $byCurrency = $volume->byCurrency;

                    foreach ($unassociatedVolume['by_currency'] as $currency => $amount) {
                        $byCurrency[$currency] = RevenueVolume::addMinor($byCurrency[$currency] ?? 0, $amount);
                    }
                } catch (FinancialValuationUnavailable) {
                    continue;
                }

                if ($requiresCount && $count < $rules['min_conversions']) {
                    continue;
                }

                if ($requiresRevenue) {
                    $currency = is_string($rules['min_revenue_currency'] ?? null) && mb_trim($rules['min_revenue_currency']) !== ''
                        ? mb_strtoupper(mb_trim($rules['min_revenue_currency']))
                        : RevenueVolume::default();

                    try {
                        $revenue = RevenueVolume::measurableIn($byCurrency, $currency, $asOf);
                    } catch (FinancialValuationUnavailable) {
                        continue;
                    }

                    if ($revenue < $rules['min_revenue']) {
                        continue;
                    }
                }
            }

            $eligible[] = (string) $program->getKey();
        }

        return $eligible;
    }

    /**
     * @return array{count: int, by_currency: array<string, int>}
     */
    private function unassociatedVolume(string $affiliateId, string $fallbackCurrency, CarbonImmutable $asOf): array
    {
        $rows = AffiliateConversion::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->where('affiliate_id', $affiliateId)
            ->whereNull('affiliate_program_id')
            ->whereNull('affiliate_link_id')
            ->whereNull('affiliate_attribution_id')
            ->whereIn('status', [ApprovedConversion::value(), PaidConversion::value()])
            ->where('occurred_at', '<=', $asOf)
            ->toBase()
            ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversion_count, COALESCE(SUM(value_minor), 0) AS revenue_minor')
            ->groupBy('commission_currency')
            ->get();

        $count = 0;
        $byCurrency = [];

        foreach ($rows as $row) {
            $count += (int) ($row->conversion_count ?? 0);
            $currency = is_string($row->currency) && mb_trim($row->currency) !== ''
                ? mb_strtoupper(mb_trim($row->currency))
                : $fallbackCurrency;

            $byCurrency[$currency] = RevenueVolume::addMinor($byCurrency[$currency] ?? 0, $row->revenue_minor);
        }

        return ['count' => $count, 'by_currency' => $byCurrency];
    }
}
