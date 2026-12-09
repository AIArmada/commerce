<?php

declare(strict_types=1);

namespace AIArmada\Growth\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

final class AssignmentResolutionCache
{
    /** @var array<string, Experiment> */
    private array $resolvedExperimentCache = [];

    /** @var array<string, EloquentCollection<int, Variant>> */
    private array $activeVariantCache = [];

    private ?string $cacheScope = null;

    public function __construct(
        private readonly ExperimentResolver $experimentResolver,
        private readonly VariantQuery $variantQuery,
    ) {}

    public function forgetActiveVariants(Experiment $experiment): void
    {
        $this->ensureCacheScope();
        unset($this->activeVariantCache[$this->runCacheKey((string) $experiment->getKey())]);
    }

    public function experiment(Experiment $experiment): Experiment
    {
        $this->ensureCacheScope();
        $cacheKey = $this->runCacheKey((string) $experiment->getKey());

        if (! isset($this->resolvedExperimentCache[$cacheKey])) {
            $this->resolvedExperimentCache[$cacheKey] = $this->experimentResolver->resolve((string) $experiment->getKey());
        }

        return $this->resolvedExperimentCache[$cacheKey];
    }

    /**
     * @return EloquentCollection<int, Variant>
     */
    public function activeVariants(Experiment $experiment): EloquentCollection
    {
        $this->ensureCacheScope();
        $cacheKey = $this->runCacheKey((string) $experiment->getKey());

        if (! isset($this->activeVariantCache[$cacheKey])) {
            $this->activeVariantCache[$cacheKey] = $this->variantQuery->forExperiment($experiment)
                ->active()
                ->where('traffic_percentage', '>', 0)
                ->orderBy('position')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        return $this->activeVariantCache[$cacheKey];
    }

    private function ensureCacheScope(): void
    {
        $scope = $this->currentScopeKey();

        if ($this->cacheScope === $scope) {
            return;
        }

        $this->cacheScope = $scope;
        $this->resolvedExperimentCache = [];
        $this->activeVariantCache = [];
    }

    private function currentScopeKey(): string
    {
        if (OwnerContext::isExplicitGlobal()) {
            return 'explicit-global';
        }

        $owner = OwnerContext::resolve();

        return $owner === null ? 'unresolved' : OwnerScopeKey::forOwner($owner);
    }

    private function runCacheKey(string $experimentId): string
    {
        return $this->currentScopeKey() . '|' . $experimentId;
    }
}
