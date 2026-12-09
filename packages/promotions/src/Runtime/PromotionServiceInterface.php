<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Runtime;

use AIArmada\CommerceSupport\Targeting\TargetingContext;
use AIArmada\Promotions\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

interface PromotionServiceInterface
{
    /**
     * Get all applicable automatic promotions for the given context.
     *
     * @return Collection<int, Promotion>
     */
    public function getApplicablePromotions(TargetingContext $context): Collection;

    /**
     * Get applicable automatic promotions at a supplied instant.
     *
     * This is the canonical evaluation core; the wall-clock method
     * delegates to it with the current instant.
     *
     * @return Collection<int, Promotion>
     */
    public function getApplicablePromotionsAsOf(TargetingContext $context, CarbonImmutable $asOf): Collection;

    public function getBestPromotion(TargetingContext $context): ?Promotion;

    public function findApplicableCodePromotion(string $code, TargetingContext $context): ?Promotion;

    /**
     * Get all stackable promotions for the given context.
     *
     * @return Collection<int, Promotion>
     */
    public function getStackablePromotions(TargetingContext $context): Collection;

    /**
     * Calculate total discount from applicable promotions.
     *
     * @return array{discount: int, applied: Collection<int, Promotion>}
     */
    public function calculateDiscounts(TargetingContext $context, int $subtotalInCents): array;
}
