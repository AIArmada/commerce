<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Request-scoped memoization for admin table lookups.
 *
 * Filament renders each column and action against the same rows, so an
 * uncached presenter repeats recipient and fraud lookups for every render.
 * The container registers this class as scoped: Octane flushes the instance
 * between requests, so no tenant-sensitive value crosses a request boundary.
 */
final class RewardAdminLookupCache
{
    /** @var array<string, string> */
    private array $recipients = [];

    /** @var array<string, mixed> */
    private array $memoized = [];

    /** @var array<string, string|null> */
    private array $fraudStatuses = [];

    /** @var array<string, bool> */
    private array $visibleRecords = [];

    public function recipientLabel(string $recipientType, string $recipientId): string
    {
        $key = $this->ownerKey() . '|' . $recipientType . '|' . $recipientId;

        if (array_key_exists($key, $this->recipients)) {
            return $this->recipients[$key];
        }

        $label = $recipientId;
        $class = Relation::getMorphedModel($recipientType) ?? $recipientType;

        if (is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)) {
            try {
                $model = $class::query()->whereKey($recipientId)->first();

                if ($model instanceof Model) {
                    $label = $this->modelLabel($model, $recipientId);
                }
            } catch (QueryException) {
                $label = $recipientId;
            }
        }

        return $this->recipients[$key] = $label;
    }

    public function labelForModel(Model $model, string $recipientId): string
    {
        return $this->modelLabel($model, $recipientId);
    }

    public function fraudStatus(string $businessKey, callable $resolve): ?string
    {
        $businessKey = $this->ownerKey() . '|' . $businessKey;

        if (array_key_exists($businessKey, $this->fraudStatuses)) {
            return $this->fraudStatuses[$businessKey];
        }

        $status = $resolve();

        if ($status !== null && ! is_string($status)) {
            throw new LogicException('Fraud status resolvers must return a string or null.');
        }

        return $this->fraudStatuses[$businessKey] = $status;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function recordVisible(string $modelClass, string $modelId, callable $resolve): bool
    {
        $key = $this->ownerKey() . '|' . $modelClass . '|' . $modelId;

        if (array_key_exists($key, $this->visibleRecords)) {
            return $this->visibleRecords[$key];
        }

        return $this->visibleRecords[$key] = (bool) $resolve();
    }

    public function remember(string $key, callable $resolve): mixed
    {
        $key = $this->ownerKey() . '|' . $key;

        if (array_key_exists($key, $this->memoized)) {
            return $this->memoized[$key];
        }

        return $this->memoized[$key] = $resolve();
    }

    private function ownerKey(): string
    {
        if (OwnerContext::isExplicitGlobal()) {
            return 'global';
        }

        $owner = OwnerContext::resolve();

        return $owner instanceof Model
            ? $owner->getMorphClass() . ':' . (string) $owner->getKey()
            : 'none';
    }

    private function modelLabel(Model $model, string $fallback): string
    {
        foreach (['email', 'name', 'display_name'] as $attribute) {
            $value = $model->getAttribute($attribute);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $fallback;
    }
}
