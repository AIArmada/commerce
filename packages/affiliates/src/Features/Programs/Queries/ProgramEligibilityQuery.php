<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEligibilityReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Support\RevenueVolume;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final readonly class ProgramEligibilityQuery implements ProgramEligibilityReader
{
    public function __construct(private ConversionStatisticsReader $statistics) {}

    public function canJoin(string $affiliateId, string $programId): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $affiliate = app(AffiliateProfileReader::class)->find($affiliateId, spl_object_id((new AffiliateProgramMembership)->getConnection()));
        $program = AffiliateProgram::query()->forOwner(includeGlobal: true)->find($programId);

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
        $connectionIdentity = spl_object_id($connection);
        $count = null;
        $byCurrency = null;
        $measured = [];
        $eligible = [];
        $asOf = CarbonImmutable::now();

        foreach ($programs as $program) {
            if ($invited ? ! $program->isActive() : ! $program->isOpen()) {
                continue;
            }

            $rules = $program->eligibility_rules ?? [];

            if (isset($rules['required_status']) && $affiliate->status !== $rules['required_status']) {
                continue;
            }

            if (isset($rules['min_conversions'])) {
                $count ??= $this->statistics->count([$affiliateId], $connectionIdentity, until: $asOf, inclusiveUntil: true);

                if ($count < $rules['min_conversions']) {
                    continue;
                }
            }

            if (isset($rules['min_revenue'])) {
                try {
                    if ($byCurrency === null) {
                        $totals = [];

                        foreach ($this->statistics->totals($affiliateId, $affiliate->currency !== null && mb_trim($affiliate->currency) !== '' ? mb_strtoupper(mb_trim($affiliate->currency)) : RevenueVolume::default(), $connectionIdentity, until: $asOf, inclusiveUntil: true) as $row) {
                            $totals[$row->currency] = $row->revenueMinor;
                        }

                        $byCurrency = $totals;
                    }

                    $currency = is_string($rules['min_revenue_currency'] ?? null) && mb_trim($rules['min_revenue_currency']) !== ''
                        ? mb_strtoupper(mb_trim($rules['min_revenue_currency']))
                        : RevenueVolume::default();

                    $revenue = $measured[$currency] ??= RevenueVolume::measurableIn($byCurrency, $currency, $asOf);
                } catch (FinancialValuationUnavailable) {
                    continue;
                }

                if ($revenue < $rules['min_revenue']) {
                    continue;
                }
            }

            $eligible[] = (string) $program->getKey();
        }

        return $eligible;
    }
}
