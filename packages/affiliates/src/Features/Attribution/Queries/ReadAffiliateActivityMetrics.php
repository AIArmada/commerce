<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScope;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScopeReader;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class ReadAffiliateActivityMetrics
{
    public function __construct(private AffiliateFactScopeReader $scope) {}

    /** @param  list<string>  $affiliateIds */
    public function countLinks(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until): int
    {
        return $this->facts(new AffiliateLink, $affiliateIds, false)
            ->whereBetween('created_at', [$from, $until])
            ->count();
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, int>
     */
    public function touchpointCounts(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until): array
    {
        return $this->facts(new AffiliateTouchpoint, $affiliateIds)
            ->whereBetween('touched_at', [$from, $until])
            ->selectRaw('touchpoint_type, COUNT(*) AS total')
            ->groupBy('touchpoint_type')
            ->pluck('total', 'touchpoint_type')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }

    /** @param  list<string>  $affiliateIds */
    public function distinctVisitors(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until): int
    {
        $facts = $this->visitorFacts($affiliateIds, $from, $until);

        return (new AffiliateTouchpoint)->getConnection()->query()->fromSub($facts, 'browser_union')->count();
    }

    /**
     * @param  list<string>  $affiliateIds
     * @param  list<string>|null  $linkIds
     * @return array<string, int>
     */
    public function distinctVisitorsByDimension(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until, ?array $linkIds = null): array
    {
        $dimension = $linkIds === null ? 'affiliate_id' : 'affiliate_link_id';
        $facts = $this->visitorFacts($affiliateIds, $from, $until, $dimension, $linkIds);

        return (new AffiliateTouchpoint)->getConnection()->query()
            ->fromSub($facts, 'browser_union')
            ->select($dimension)
            ->selectRaw('COUNT(*) AS total')
            ->groupBy($dimension)
            ->pluck('total', $dimension)
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, int>
     */
    public function touchpointsByDay(array $affiliateIds, string $type, DateTimeInterface $from, DateTimeInterface $until, DateTimeZone $timezone): array
    {
        return $this->facts(new AffiliateTouchpoint, $affiliateIds)
            ->where('touchpoint_type', $type)
            ->whereBetween('touched_at', [$from, $until])
            ->selectRaw('timezone(?, touched_at)::date AS local_day, COUNT(*) AS total', [$timezone->getName()])
            ->groupBy('local_day')
            ->pluck('total', 'local_day')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }

    /** @param  list<string>  $affiliateIds */
    public function latestFactAt(array $affiliateIds): ?CarbonImmutable
    {
        $latest = [
            $this->facts(new AffiliateTouchpoint, $affiliateIds)->max('touched_at'),
            $this->facts(new AffiliateAttribution, $affiliateIds)->max('first_seen_at'),
        ];

        $newest = null;

        foreach ($latest as $value) {
            if ($value === null) {
                continue;
            }

            $at = CarbonImmutable::parse($value, 'UTC');

            if ($newest === null || $at->greaterThan($newest)) {
                $newest = $at;
            }
        }

        return $newest;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @param  list<string>|null  $linkIds
     */
    private function visitorFacts(array $affiliateIds, DateTimeInterface $from, DateTimeInterface $until, ?string $dimension = null, ?array $linkIds = null): Builder
    {
        $columns = $dimension === null ? ['visitor_key'] : [$dimension, 'visitor_key'];
        $landings = $this->facts(new AffiliateAttribution, $affiliateIds)
            ->select($columns)
            ->where('attribution_type', 'landing')
            ->whereBetween('first_seen_at', [$from, $until])
            ->whereNotNull('visitor_key')
            ->where('visitor_key', '!=', '');
        $visits = $this->facts(new AffiliateTouchpoint, $affiliateIds)
            ->select($columns)
            ->where('touchpoint_type', 'visit')
            ->whereBetween('touched_at', [$from, $until])
            ->whereNotNull('visitor_key')
            ->where('visitor_key', '!=', '');

        if ($landings->getConnection() !== $visits->getConnection()) {
            throw new LogicException('Visitor reporting requires a shared database connection.');
        }

        if ($linkIds !== null) {
            $link = new AffiliateLink;

            if ($link->getConnection() !== $landings->getConnection()) {
                throw new LogicException('Link reporting requires a shared database connection.');
            }

            foreach ([[$landings, new AffiliateAttribution], [$visits, new AffiliateTouchpoint]] as [$query, $fact]) {
                $table = $fact->getTable();
                $query->whereIn('affiliate_link_id', $linkIds)
                    ->whereExists(static function (Builder $match) use ($link, $table): void {
                        $match->from($link->getTable() . ' as reporting_link')
                            ->selectRaw('1')
                            ->whereColumn('reporting_link.id', $table . '.affiliate_link_id')
                            ->whereColumn('reporting_link.affiliate_id', $table . '.affiliate_id');
                    });
            }
        }

        return $landings->union($visits);
    }

    /** @param  list<string>  $affiliateIds */
    private function facts(Model $model, array $affiliateIds, bool $matchFactOwner = true): Builder
    {
        return $this->scope->restrict($model->getConnection()->table($model->getTable()), new AffiliateFactScope($model->getTable(), $affiliateIds, $matchFactOwner));
    }
}
