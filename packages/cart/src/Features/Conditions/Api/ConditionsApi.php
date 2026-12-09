<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Conditions\Api;

use AIArmada\Cart\Data\ConditionData;

interface ConditionsApi
{
    public function conditionModelClass(): string;

    public function ownerScopingEnabled(): bool;

    public function includeGlobalRecords(): bool;

    public function isConditionGlobalOutsideExplicitGlobalContext(?string $ownerType, string | int | null $ownerId): bool;

    /**
     * @param  array{factory_keys?: array<int, string>, context?: array<string, mixed>}|null  $rules
     * @return array{factory_keys: array<int, string>, context: array<string, mixed>}|null
     */
    public function normalizeRulesDefinition(?array $rules, bool $isDynamic): ?array;

    /** @param array<string, mixed> $attributes */
    public function createCondition(array $attributes): ConditionData;

    /** @param array<string, mixed> $attributes */
    public function updateCondition(string $conditionId, array $attributes): ConditionData;

    public function deleteCondition(string $conditionId): bool;

    public function requireOwnedCondition(string $conditionId): ConditionData;

    public function applyCondition(string $snapshotId, string $conditionId, ?string $customName = null): string;

    public function applyConditionToItem(string $snapshotId, string $itemId, string $conditionId, ?string $customName = null): string;

    /** @param array<string, mixed> $data */
    public function applyCustomCondition(string $snapshotId, array $data): string;

    public function removeSnapshotCondition(string $snapshotConditionId): bool;

    public function clearSnapshotConditions(string $snapshotId): void;

    public function clearSnapshotConditionsByType(string $snapshotId, string $type): void;

    /** @return array<string, string> */
    public function searchConditionOptions(string $search, bool $forItems): array;

    public function conditionLabel(string | int $conditionId, bool $forItems = false): ?string;

    public function dispatchRemoveConditionFromAllCarts(string $conditionId): void;
}
