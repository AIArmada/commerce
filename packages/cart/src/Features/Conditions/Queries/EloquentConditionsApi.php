<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Conditions\Queries;

use AIArmada\Cart\Data\ConditionData;
use AIArmada\Cart\Features\Conditions\Actions\ApplyStoredCondition;
use AIArmada\Cart\Features\Conditions\Actions\DeleteStoredCondition;
use AIArmada\Cart\Features\Conditions\Actions\RemoveStoredConditions;
use AIArmada\Cart\Features\Conditions\Actions\SaveStoredCondition;
use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\Cart\Features\Conditions\EntryPoints\Jobs\RemoveConditionFromAllCartsJob;
use AIArmada\Cart\Features\Conditions\Models\Condition;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentConditionsApi implements ConditionsApi
{
    public function __construct(
        private SaveStoredCondition $saveCondition,
        private DeleteStoredCondition $deleteCondition,
        private ApplyStoredCondition $applyCondition,
        private RemoveStoredConditions $removeConditions,
    ) {}

    public function conditionModelClass(): string
    {
        return Condition::class;
    }

    public function ownerScopingEnabled(): bool
    {
        return Condition::ownerScopingEnabled();
    }

    public function includeGlobalRecords(): bool
    {
        return Condition::ownerScopeConfig()->includeGlobal;
    }

    public function isConditionGlobalOutsideExplicitGlobalContext(?string $ownerType, string | int | null $ownerId): bool
    {
        return Condition::ownerScopingEnabled()
            && $ownerType === null
            && $ownerId === null
            && ! OwnerContext::isExplicitGlobal();
    }

    public function normalizeRulesDefinition(?array $rules, bool $isDynamic): ?array
    {
        return Condition::normalizeRulesDefinition($rules, $isDynamic);
    }

    public function createCondition(array $attributes): ConditionData
    {
        return $this->conditionData($this->saveCondition->create($attributes));
    }

    public function updateCondition(string $conditionId, array $attributes): ConditionData
    {
        return $this->conditionData($this->saveCondition->update($this->condition($conditionId), $attributes));
    }

    public function deleteCondition(string $conditionId): bool
    {
        return $this->deleteCondition->execute($this->condition($conditionId));
    }

    public function requireOwnedCondition(string $conditionId): ConditionData
    {
        if (! Condition::ownerScopingEnabled()) {
            return $this->conditionData($this->condition($conditionId));
        }

        /** @var Condition $owned */
        $owned = OwnerWriteGuard::findOrFailForOwner(
            Condition::class,
            $conditionId,
            includeGlobal: false,
            message: 'Condition is not accessible in the current owner scope.',
        );

        return $this->conditionData($owned);
    }

    public function applyCondition(string $snapshotId, string $conditionId, ?string $customName = null): string
    {
        return $this->applyCondition->apply($snapshotId, $conditionId, $customName)->getName();
    }

    public function applyConditionToItem(string $snapshotId, string $itemId, string $conditionId, ?string $customName = null): string
    {
        return $this->applyCondition->applyToItem($snapshotId, $itemId, $conditionId, $customName)->getName();
    }

    public function applyCustomCondition(string $snapshotId, array $data): string
    {
        return $this->applyCondition->applyCustom($snapshotId, $data)->getName();
    }

    public function removeSnapshotCondition(string $snapshotConditionId): bool
    {
        return $this->removeConditions->removeSnapshotCondition($snapshotConditionId);
    }

    public function clearSnapshotConditions(string $snapshotId): void
    {
        $this->removeConditions->clearAll($snapshotId);
    }

    public function clearSnapshotConditionsByType(string $snapshotId, string $type): void
    {
        $this->removeConditions->clearByType($snapshotId, $type);
    }

    public function searchConditionOptions(string $search, bool $forItems): array
    {
        $needle = LikeSearch::contains(mb_trim($search));

        /** @var array<string, string> $options */
        $options = $this->scopedConditionQuery($forItems)
            ->where(function (Builder $query) use ($needle): void {
                LikeSearch::whereLike($query, 'name', $needle);
                LikeSearch::orWhereLike($query, 'display_name', $needle);
            })
            ->orderBy('type')
            ->orderBy('name')
            ->limit(50)
            ->pluck('display_name', 'id')
            ->all();

        return $options;
    }

    public function conditionLabel(string | int $conditionId, bool $forItems = false): ?string
    {
        $condition = $this->scopedConditionQuery($forItems)->find($conditionId);

        if (! $condition instanceof Condition) {
            return null;
        }

        $label = $condition->getAttribute('display_name') ?? $condition->getAttribute('name');

        return is_string($label) ? $label : null;
    }

    public function dispatchRemoveConditionFromAllCarts(string $conditionId): void
    {
        dispatch(RemoveConditionFromAllCartsJob::forCondition($this->condition($conditionId)));
    }

    private function condition(string $conditionId): Condition
    {
        return Condition::query()->withoutGlobalScope(OwnerScope::class)->findOrFail($conditionId);
    }

    private function conditionData(Condition $condition): ConditionData
    {
        $ownerId = $condition->getAttribute('owner_id');

        return new ConditionData(
            id: (string) $condition->getKey(),
            name: (string) $condition->getAttribute('name'),
            displayName: is_string($condition->getAttribute('display_name')) ? $condition->getAttribute('display_name') : null,
            isGlobal: (bool) $condition->getAttribute('is_global'),
            ownerType: is_string($condition->getAttribute('owner_type')) ? $condition->getAttribute('owner_type') : null,
            ownerId: is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
        );
    }

    /**
     * @return Builder<Condition>
     */
    private function scopedConditionQuery(bool $forItems): Builder
    {
        $query = Condition::query()->active();

        if ($forItems) {
            $query
                ->forItems()
                ->where('is_dynamic', false);
        }

        if (! Condition::ownerScopingEnabled()) {
            return $query;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            Condition::class . ' requires an owner context or explicit global context.',
        );

        if ($owner === null) {
            return $query->globalOnly();
        }

        return $query->forOwner($owner, OwnerScopeConfigFactory::fromConfig('cart.owner')->includeGlobal);
    }
}
