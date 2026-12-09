<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Widgets;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\AffiliateStatus;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Features\Identity\Api\AffiliateResourceAccess;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateUplineResource;
use AIArmada\FilamentAffiliates\Support\ConversionCountProjection;
use AIArmada\FilamentAffiliates\Support\RankLabelProjection;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class UplineVisualizationWidget extends Widget
{
    public static function canView(): bool
    {
        return app(AffiliateResourceAccess::class)->canViewAny()
            && AffiliateUplineResource::canViewAny();
    }

    public const int MAX_DEPTH = 5;

    public const int MAX_BREADTH = 25;

    public ?string $affiliateId = null;

    public int $depth = 3;

    protected static ?int $sort = 5;

    protected int | string | array $columnSpan = 'full';

    /** @var view-string */
    protected string $view = 'filament-affiliates::widgets.upline-visualization';

    public function mount(?string $affiliateId = null): void
    {
        $this->affiliateId = $affiliateId;
        $this->depth = $this->clampedDepth($this->depth);
    }

    public function updatedDepth(mixed $value): void
    {
        $this->depth = $this->clampedDepth(is_numeric($value) ? (int) $value : 3);
    }

    private function clampedDepth(int $depth): int
    {
        return max(1, min(self::MAX_DEPTH, $depth));
    }

    /** @return array<int, array<string, mixed>> */
    public function getUplineData(): array
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        /** @var Model|null $owner */
        $owner = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerContext::resolve()
            : null;

        if (! $this->affiliateId) {
            $roots = $affiliateClass::query()
                ->when(
                    OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled,
                    fn (Builder $query): Builder => $this->ownerScoped($query, $owner),
                )
                ->whereNull('parent_affiliate_id')
                ->where('status', AffiliateStatus::normalize(Active::class))
                ->addSelect(['rank_name' => RankLabelProjection::query()])
                ->withCount('children')->addSelect(['conversions_count' => ConversionCountProjection::query()])
                ->limit(10)
                ->get();

            return $roots->map(fn (Model $a) => $this->buildNode($a, 0))->all();
        }

        $affiliate = $affiliateClass::query()
            ->when(
                OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled,
                fn (Builder $query): Builder => $this->ownerScoped($query, $owner),
            )
            ->whereKey($this->affiliateId)
            ->addSelect(['rank_name' => RankLabelProjection::query()])
            ->withCount('children')->addSelect(['conversions_count' => ConversionCountProjection::query()])
            ->first();

        if (! $affiliate) {
            return [];
        }

        return [$this->buildNode($affiliate, 0)];
    }

    /** @return array{total_affiliates: int, active_affiliates: int, max_depth: int, avg_children: float} */
    public function getUplineStats(): array
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        /** @var Model|null $owner */
        $owner = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerContext::resolve()
            : null;

        return [
            'total_affiliates' => $affiliateClass::query()
                ->when(
                    OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled,
                    fn (Builder $query): Builder => $this->ownerScoped($query, $owner),
                )
                ->count(),
            'active_affiliates' => $affiliateClass::query()
                ->when(
                    OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled,
                    fn (Builder $query): Builder => $this->ownerScoped($query, $owner),
                )
                ->where('status', AffiliateStatus::normalize(Active::class))
                ->count(),
            'max_depth' => $this->calculateMaxDepth(),
            'avg_children' => $this->calculateAverageChildren(),
        ];
    }

    /** @return array<string, mixed> */
    private function buildNode(Model $affiliate, int $currentDepth): array
    {
        $children = [];

        if ($currentDepth < $this->clampedDepth($this->depth)) {
            $children = $this->childAffiliates($affiliate)
                ->where('status', AffiliateStatus::normalize(Active::class))
                ->addSelect(['rank_name' => RankLabelProjection::query()])
                ->withCount('children')->addSelect(['conversions_count' => ConversionCountProjection::query()])
                ->limit(self::MAX_BREADTH)
                ->get()
                ->map(fn (Model $child) => $this->buildNode($child, $currentDepth + 1))
                ->all();
        }

        $conversionsCount = is_numeric($affiliate->getAttribute('conversions_count'))
            ? (int) $affiliate->getAttribute('conversions_count')
            : app(ConversionStatisticsReader::class)->count([(string) $affiliate->getKey()], spl_object_id($affiliate->getConnection()));

        $childrenCount = is_numeric($affiliate->getAttribute('children_count'))
            ? (int) $affiliate->getAttribute('children_count')
            : $this->childAffiliates($affiliate)->count();

        return [
            'id' => $affiliate->getAttribute('id'),
            'name' => $affiliate->getAttribute('name'),
            'code' => $affiliate->getAttribute('code'),
            'status' => AffiliateStatus::normalize($this->affiliateStatusValue($affiliate)),
            'rank' => $affiliate->getAttribute('rank_name'),
            'conversions' => $conversionsCount,
            'children' => $children,
            'children_count' => $childrenCount,
        ];
    }

    private function ownerScoped(Builder $query, ?Model $owner): Builder
    {
        $model = $query->getModel();

        return method_exists($model, 'scopeForOwner')
            ? $model->scopeForOwner($query, $owner)
            : $query;
    }

    /**
     * @return Builder<Model>
     */
    private function childAffiliates(Model $affiliate): Builder
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        return $affiliateClass::query()->where('parent_affiliate_id', $affiliate->getKey());
    }

    private function affiliateStatusValue(Model $affiliate): string | AffiliateStatus
    {
        $status = $affiliate->getAttribute('status');

        if ($status instanceof AffiliateStatus) {
            return $status;
        }

        return is_string($status) ? $status : (string) $status;
    }

    private function calculateMaxDepth(): int
    {
        return 5;
    }

    private function calculateAverageChildren(): float
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        /** @var Model|null $owner */
        $owner = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerContext::resolve()
            : null;

        $counted = $affiliateClass::query()
            ->when(
                OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled,
                fn (Builder $query): Builder => $this->ownerScoped($query, $owner),
            )
            ->whereHas('children')
            ->withCount('children');

        $average = DB::query()->fromSub($counted->getQuery(), 'counted')->avg('children_count');

        return round((float) $average, 1);
    }
}
