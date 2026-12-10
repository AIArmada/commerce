<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScope;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScopeReader;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;

final readonly class ReadAffiliateConversionMetrics
{
    public function __construct(private AffiliateFactScopeReader $scope) {}

    /**
     * @param  list<string>  $affiliateIds
     * @param  list<string>  $types
     * @return list<array{status: string, type: string, count: int}>
     */
    public function counts(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until, array $types = []): array
    {
        $query = $this->facts($affiliateIds)->whereBetween('occurred_at', [$from, $until]);

        if ($types !== []) {
            $query->whereIn('conversion_type', $types);
        }

        return array_values($query->select('status', 'conversion_type')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('status', 'conversion_type')
            ->orderBy('status')
            ->orderBy('conversion_type')
            ->get()
            ->map(static fn (object $row): array => [
                'status' => (string) $row->status,
                'type' => (string) $row->conversion_type,
                'count' => (int) $row->total,
            ])
            ->all());
    }

    /** @param  list<string>  $affiliateIds */
    public function latestFactAt(array $affiliateIds): ?CarbonImmutable
    {
        $latest = $this->facts($affiliateIds)->max('occurred_at');

        return $latest === null ? null : CarbonImmutable::parse($latest, 'UTC');
    }

    /** @param  list<string>  $affiliateIds */
    private function facts(array $affiliateIds): Builder
    {
        $conversion = new AffiliateConversion;
        $table = $conversion->getTable();

        return $this->scope->restrict($conversion->getConnection()->table($table), new AffiliateFactScope($table, $affiliateIds));
    }
}
