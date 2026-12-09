<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineContext;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineResult;
use AIArmada\Cart\Runtime\Conditions\Pipeline\LazyConditionPipeline;

trait HasLazyPipeline
{
    private ?LazyConditionPipeline $lazyPipeline = null;

    private bool $lazyPipelineEnabled = true;

    public function withLazyPipeline(bool $enabled = true): static
    {
        $this->lazyPipelineEnabled = $enabled;

        if (! $enabled) {
            $this->lazyPipeline = null;
        }

        return $this;
    }

    public function withoutLazyPipeline(): static
    {
        return $this->withLazyPipeline(false);
    }

    public function isLazyPipelineEnabled(): bool
    {
        return $this->lazyPipelineEnabled && config('cart.performance.lazy_pipeline', true);
    }

    public function invalidatePipelineCache(): void
    {
        if ($this->lazyPipeline !== null) {
            $this->lazyPipeline->invalidate();
        }

        $this->lazyPipeline = null;
    }

    /**
     * Get lazy pipeline statistics for monitoring/debugging.
     *
     * @return array{cached_phases: int, is_stale: bool, has_full_result: bool}
     */
    public function getPipelineCacheStats(): array
    {
        if ($this->lazyPipeline === null) {
            return [
                'cached_phases' => 0,
                'is_stale' => true,
                'has_full_result' => false,
            ];
        }

        return $this->lazyPipeline->getCacheStats();
    }

    protected function getLazyPipeline(): LazyConditionPipeline
    {
        if ($this->lazyPipeline === null || ! $this->lazyPipeline->isCached()) {
            $this->evaluateDynamicConditionsIfDirty();

            $context = ConditionPipelineContext::fromCart($this);

            if (isset($this->pipelineFactory)) {
                $this->lazyPipeline = $this->pipelineFactory->createLazy($context);
            } else {
                $this->lazyPipeline = new LazyConditionPipeline($context);
            }
        }

        return $this->lazyPipeline;
    }

    protected function evaluatePipelineWithCaching(): ConditionPipelineResult
    {
        if (! $this->isLazyPipelineEnabled()) {
            return $this->evaluateConditionPipeline();
        }

        return $this->getLazyPipeline()->getFullResult();
    }

    protected function getSubtotalWithLazyPipeline(): int
    {
        if (! $this->isLazyPipelineEnabled()) {
            $this->evaluateDynamicConditionsIfDirty();

            return $this->evaluateConditionPipeline()->subtotal();
        }

        return $this->getLazyPipeline()->getSubtotal();
    }

    protected function getTotalWithLazyPipeline(): int
    {
        if (! $this->isLazyPipelineEnabled()) {
            $this->evaluateDynamicConditionsIfDirty();

            return $this->evaluateConditionPipeline()->total();
        }

        return $this->getLazyPipeline()->getTotal();
    }
}
