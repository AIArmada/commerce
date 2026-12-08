<?php

declare(strict_types=1);

namespace AIArmada\Growth\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant;
use Closure;
use Illuminate\Database\Eloquent\Collection;

final class AssignmentResolutionMemo
{
    /** @var array<string, Experiment> */
    private array $experiments = [];

    /** @var array<string, Collection<int, Variant>> */
    private array $variants = [];

    private ?string $scope = null;

    /** @param  Closure(): Experiment  $load */
    public function experiment(string $id, Closure $load): Experiment
    {
        $this->ensureScope();

        return $this->experiments[$id] ??= $load();
    }

    /**
     * @param  Closure(): Collection<int, Variant>  $load
     * @return Collection<int, Variant>
     */
    public function variants(string $id, Closure $load): Collection
    {
        $this->ensureScope();

        return $this->variants[$id] ??= $load();
    }

    public function forgetVariants(string $id): void
    {
        $this->ensureScope();
        unset($this->variants[$id]);
    }

    private function ensureScope(): void
    {
        $scope = $this->currentScope();

        if ($this->scope === $scope) {
            return;
        }

        $this->scope = $scope;
        $this->experiments = [];
        $this->variants = [];
    }

    private function currentScope(): string
    {
        if (OwnerContext::isExplicitGlobal()) {
            return 'explicit-global';
        }

        $owner = OwnerContext::resolve();

        return $owner === null ? 'unresolved' : OwnerScopeKey::forOwner($owner);
    }
}
