<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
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
    private const int FRAUD_BATCH_SIZE = 100;

    /** @var array<string, string> */
    private array $recipients = [];

    /** @var array<string, mixed> */
    private array $memoized = [];

    /** @var array<string, string|null> */
    private array $fraudStatuses = [];

    /** @var array<string, bool> */
    private array $visibleRecords = [];

    /** @var array<string, string|null> */
    private array $awardRecipients = [];

    public function recipientLabel(string $recipientType, string $recipientId): string
    {
        if ($recipientType === '' || $recipientId === '') {
            return $recipientId;
        }

        $key = $this->recipientKey($recipientType, $recipientId);

        if (array_key_exists($key, $this->recipients)) {
            return $this->recipients[$key];
        }

        $this->preloadRecipientPairs([$recipientType => [$recipientId => true]]);

        return $this->recipients[$key] ?? $recipientId;
    }

    /**
     * Batch-load labels for the visible table page, one typed Eloquent query
     * per recipient morph type. Recipient global scopes and each model's own
     * connection apply; a raw cross-table subselect cannot preserve either.
     *
     * @param  iterable<mixed>  $records
     */
    public function preloadRecipients(
        iterable $records,
        string $typeAttribute = 'recipient_type',
        string $idAttribute = 'recipient_id',
    ): void {
        $pairs = [];

        foreach ($records as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            $type = $record->getAttribute($typeAttribute);
            $id = $record->getAttribute($idAttribute);

            if (! is_string($type) || $type === '' || (! is_string($id) && ! is_int($id)) || (string) $id === '') {
                continue;
            }

            $pairs[$type][(string) $id] = true;
        }

        $this->preloadRecipientPairs($pairs);
    }

    /**
     * Batch-load fraud statuses for the visible table page, one bounded
     * source-reader call per batch rather than one read per distinct key.
     *
     * @param  iterable<mixed>  $records
     */
    public function preloadFraudStatuses(
        iterable $records,
        string $keyAttribute = 'source_business_key',
    ): void {
        $keys = [];
        $prefix = $this->ownerKey() . '|';

        foreach ($records as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            $key = $record->getAttribute($keyAttribute);

            if (is_string($key) && $key !== '' && ! array_key_exists($prefix . $key, $this->fraudStatuses)) {
                $keys[$key] = true;
            }
        }

        if ($keys === []) {
            return;
        }

        foreach (array_chunk(array_map(strval(...), array_keys($keys)), self::FRAUD_BATCH_SIZE) as $chunk) {
            $facts = app(RewardSourceFactReader::class)->readMany($chunk);

            foreach ($chunk as $key) {
                $fact = $facts[$key] ?? null;
                $this->fraudStatuses[$prefix . $key] = $fact?->fraudStatus->value;
            }
        }
    }

    /**
     * Resolve labels for records that reference an award (payouts/appeals).
     *
     * @param  iterable<mixed>  $records
     */
    public function preloadRecipientsViaAward(
        iterable $records,
        string $awardAttribute = 'award_id',
    ): void {
        $awardIds = [];
        $prefix = $this->ownerKey() . '|';

        foreach ($records as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            $awardId = $record->getAttribute($awardAttribute);

            if (is_string($awardId) && Str::isUuid($awardId) && ! array_key_exists($prefix . $awardId, $this->awardRecipients)) {
                $awardIds[$awardId] = true;
            }
        }

        if ($awardIds === []) {
            return;
        }

        $awards = RewardAward::query()
            ->whereIn('program_id', RewardProgramScopeQuery::scopedProgramIds())
            ->whereKey(array_keys($awardIds))
            ->get(['id', 'recipient_type', 'recipient_id']);

        foreach (array_keys($awardIds) as $awardId) {
            $this->awardRecipients[$prefix . $awardId] = null;
        }

        $pairs = [];

        foreach ($awards as $award) {
            $pairs[(string) $award->recipient_type][(string) $award->recipient_id] = true;
        }

        $this->preloadRecipientPairs($pairs);

        foreach ($awards as $award) {
            $this->awardRecipients[$prefix . (string) $award->getKey()] = $this->recipients[
                $this->recipientKey((string) $award->recipient_type, (string) $award->recipient_id)
            ] ?? (string) $award->recipient_id;
        }
    }

    public function awardRecipientLabel(string $awardId, string $fallback = ''): string
    {
        return $this->awardRecipients[$this->ownerKey() . '|' . $awardId] ?? $fallback;
    }

    /**
     * Mark records resolved by a safely scoped table query. A later
     * direct-record canView() on the same instance still misses the cache and
     * performs the scoped existence check, so direct access remains guarded.
     *
     * @param  iterable<mixed>  $records
     */
    public function markListed(iterable $records): void
    {
        foreach ($records as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            $this->visibleRecords[$this->ownerKey() . '|' . $record::class . '|' . (string) $record->getKey()] = true;
        }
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

    /**
     * @param  array<string, array<int|string, true>>  $pairs
     */
    private function preloadRecipientPairs(array $pairs): void
    {
        $prefix = $this->ownerKey() . '|';

        foreach ($pairs as $type => $ids) {
            $keys = [];

            foreach (array_keys($ids) as $id) {
                $id = (string) $id;
                $cacheKey = $prefix . $type . '|' . $id;

                if (! array_key_exists($cacheKey, $this->recipients)) {
                    $this->recipients[$cacheKey] = $id;
                    $keys[] = $id;
                }
            }

            if ($keys === []) {
                continue;
            }

            $class = Relation::getMorphedModel($type) ?? $type;

            if ($type === 'user' && (! is_string($class) || ! class_exists($class))) {
                $configured = config('auth.providers.users.model');
                $class = is_string($configured) ? $configured : $class;
            }

            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            try {
                $query = $class::query();

                if (in_array(HasUuids::class, class_uses_recursive($query->getModel()), true)) {
                    $keys = array_values(array_filter($keys, Str::isUuid(...)));
                }

                if ($keys === []) {
                    continue;
                }

                $models = $query->whereKey($keys)->get();

                foreach ($models as $model) {
                    if (! $model instanceof Model) {
                        continue;
                    }

                    $id = (string) $model->getKey();
                    $this->recipients[$prefix . $type . '|' . $id] = $this->modelLabel($model, $id);
                }
            } catch (QueryException) {
            }
        }
    }

    private function recipientKey(string $recipientType, string $recipientId): string
    {
        return $this->ownerKey() . '|' . $recipientType . '|' . $recipientId;
    }

    private function ownerKey(): string
    {
        $visibility = OwnerScopeOverride::suppressIncludeGlobal() ? 'owned' : 'default';

        if (OwnerContext::isExplicitGlobal()) {
            return 'global|' . $visibility;
        }

        $owner = OwnerContext::resolve();

        return ($owner instanceof Model
            ? $owner->getMorphClass() . ':' . (string) $owner->getKey()
            : 'none') . '|' . $visibility;
    }

    private function modelLabel(Model $model, string $fallback): string
    {
        foreach (['email', 'name', 'display_name'] as $attribute) {
            if (! array_key_exists($attribute, $model->getAttributes())
                && ! $model->hasGetMutator($attribute)
                && ! $model->hasAttributeMutator($attribute)) {
                continue;
            }

            $value = $model->getAttribute($attribute);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $fallback;
    }
}
