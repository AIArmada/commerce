<?php

declare(strict_types=1);

namespace AIArmada\Growth\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Growth\Queries\ExperimentResolver;
use AIArmada\Growth\Queries\ScopeSignalQueryToOwner;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $experiment_id
 * @property string $variant_id
 * @property string|null $signal_identity_id
 * @property string|null $signal_session_id
 * @property string $subject_key
 * @property int $bucket
 * @property array<string, mixed>|null $metadata
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property CarbonImmutable $assigned_at
 * @property CarbonImmutable|null $first_exposed_at
 * @property CarbonImmutable|null $last_seen_at
 * @property-read Experiment $experiment
 * @property-read Variant $variant
 * @property-read Model|null $identity
 * @property-read Model|null $session
 */
final class Assignment extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'growth.owner';

    /** @var list<string> */
    protected $fillable = [
        'experiment_id',
        'variant_id',
        'signal_identity_id',
        'signal_session_id',
        'subject_key',
        'bucket',
        'metadata',
        'assigned_at',
        'first_exposed_at',
        'last_seen_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'bucket' => 'integer',
        'metadata' => 'array',
        'assigned_at' => 'immutable_datetime',
        'first_exposed_at' => 'immutable_datetime',
        'last_seen_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $tables = config('growth.database.tables', []);
        $prefix = config('growth.database.table_prefix', 'growth_');

        return $tables['assignments'] ?? $prefix . 'assignments';
    }

    /**
     * @return BelongsTo<Experiment, $this>
     */
    public function experiment(): BelongsTo
    {
        return $this->belongsTo(Experiment::class, 'experiment_id');
    }

    /**
     * @return BelongsTo<Variant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(app(IngestionApi::class)->signalIdentityModelClass(), 'signal_identity_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(app(IngestionApi::class)->signalSessionModelClass(), 'signal_session_id');
    }

    protected static function booted(): void
    {
        static::creating(function (Assignment $assignment): void {
            $assignment->assigned_at ??= CarbonImmutable::now();
            $assignment->first_exposed_at ??= $assignment->assigned_at;
            $assignment->last_seen_at ??= $assignment->assigned_at;
            $assignment->assertExperimentAndVariantConsistency();
        });

        static::saving(function (Assignment $assignment): void {
            if (! $assignment->exists) {
                return;
            }

            if ($assignment->isDirty('experiment_id')) {
                throw new InvalidArgumentException('Assignment experiment_id cannot be changed after creation.');
            }

            if ($assignment->isDirty('variant_id')) {
                throw new InvalidArgumentException('Assignment variant_id cannot be changed after creation.');
            }

            $dirty = array_keys($assignment->getDirty());

            if (count(array_diff($dirty, ['assigned_at', 'first_exposed_at', 'last_seen_at', 'metadata'])) === 0) {
                return;
            }

            $assignment->assertExperimentAndVariantConsistency();
        });
    }

    private function assertExperimentAndVariantConsistency(): void
    {
        $experiment = app(ExperimentResolver::class)->resolve(
            (string) $this->experiment_id,
            message: 'Assignment experiment is not accessible in the current owner scope.',
        );

        if (! $this->exists && $this->owner_type === null && $this->owner_id === null) {
            $this->owner_type = $experiment->owner_type;
            $this->owner_id = $experiment->owner_id;
        }

        /** @var Variant $variant */
        $variant = $this->resolveAccessibleModel(
            Variant::class,
            (string) $this->variant_id,
            'Assignment variant is not accessible in the current owner scope.',
        );

        if ($variant->experiment_id !== $experiment->getKey()) {
            throw new InvalidArgumentException('Assignment variant must belong to the same experiment.');
        }

        $resolvedIdentityId = null;

        if (is_string($this->signal_identity_id) && $this->signal_identity_id !== '') {
            $identity = $this->resolveSignalIdentityForExperiment(
                $experiment,
                $this->signal_identity_id,
                'Assignment signal identity is not accessible in the current owner scope.',
            );

            if ((string) $identity->getAttribute('tracked_property_id') !== (string) $experiment->tracked_property_id) {
                throw new InvalidArgumentException('Assignment signal identity must belong to the same tracked property as the experiment.');
            }

            $resolvedIdentityId = (string) $identity->getKey();
        }

        if (is_string($this->signal_session_id) && $this->signal_session_id !== '') {
            $session = $this->resolveSignalSessionForExperiment(
                $experiment,
                $this->signal_session_id,
                'Assignment signal session is not accessible in the current owner scope.',
            );

            if ((string) $session->getAttribute('tracked_property_id') !== (string) $experiment->tracked_property_id) {
                throw new InvalidArgumentException('Assignment signal session must belong to the same tracked property as the experiment.');
            }

            $sessionIdentityIdValue = $session->getAttribute('signal_identity_id');
            $sessionIdentityId = is_scalar($sessionIdentityIdValue) && (string) $sessionIdentityIdValue !== ''
                ? (string) $sessionIdentityIdValue
                : null;

            if ($resolvedIdentityId !== null && $sessionIdentityId !== null && $sessionIdentityId !== $resolvedIdentityId) {
                throw new InvalidArgumentException('Assignment signal session must match the provided signal identity.');
            }
        }

        if ($experiment->owner_type !== $this->owner_type || (string) $experiment->owner_id !== (string) $this->owner_id) {
            throw new InvalidArgumentException('Assignment owner must match the parent experiment owner.');
        }
    }

    private function resolveSignalIdentityForExperiment(Experiment $experiment, string $id, string $message): Model
    {
        /** @var class-string<Model> $identityModelClass */
        $identityModelClass = app(IngestionApi::class)->signalIdentityModelClass();

        return $this->resolveSignalModelForExperiment($identityModelClass, $experiment, $id, $message);
    }

    private function resolveSignalSessionForExperiment(Experiment $experiment, string $id, string $message): Model
    {
        /** @var class-string<Model> $sessionModelClass */
        $sessionModelClass = app(IngestionApi::class)->signalSessionModelClass();

        return $this->resolveSignalModelForExperiment($sessionModelClass, $experiment, $id, $message);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    private function resolveSignalModelForExperiment(string $modelClass, Experiment $experiment, string $id, string $message): Model
    {
        /** @var Builder<TModel> $query */
        $query = $modelClass::query();
        $modelOwnerScopingEnabled = $this->modelOwnerScopingEnabled($modelClass);

        if (Experiment::ownerScopeConfig()->enabled || $modelOwnerScopingEnabled) {
            $query = app(ScopeSignalQueryToOwner::class)->handle(
                $query,
                $this->signalOwnerForExperiment($experiment),
            );
        }

        $model = $query->whereKey($id)->first();

        if ($model instanceof Model) {
            return $model;
        }

        if (Experiment::ownerScopeConfig()->enabled || $modelOwnerScopingEnabled) {
            throw new AuthorizationException($message);
        }

        throw new InvalidArgumentException($message);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function modelOwnerScopingEnabled(string $modelClass): bool
    {
        if (! method_exists($modelClass, 'ownerScopeConfig')) {
            return false;
        }

        $config = $modelClass::ownerScopeConfig();

        return $config instanceof OwnerScopeConfig && $config->enabled;
    }

    private function signalOwnerForExperiment(Experiment $experiment): ?Model
    {
        if (Experiment::ownerScopeConfig()->enabled) {
            return OwnerContext::fromTypeAndId($experiment->owner_type, $experiment->owner_id);
        }

        $trackedProperty = $this->trackedPropertyForExperiment($experiment);

        if ($trackedProperty instanceof Model) {
            return OwnerContext::fromTypeAndId(
                $this->nullableStringAttribute($trackedProperty, 'owner_type'),
                $this->nullableStringAttribute($trackedProperty, 'owner_id'),
            );
        }

        return null;
    }

    private function trackedPropertyForExperiment(Experiment $experiment): ?Model
    {
        if ($experiment->relationLoaded('trackedProperty') && $experiment->trackedProperty instanceof Model) {
            return $experiment->trackedProperty;
        }

        /** @var class-string<Model> $trackedPropertyModelClass */
        $trackedPropertyModelClass = app(IngestionApi::class)->trackedPropertyModelClass();
        $trackedProperty = $trackedPropertyModelClass::query()
            ->whereKey((string) $experiment->tracked_property_id)
            ->first();

        return $trackedProperty instanceof Model ? $trackedProperty : null;
    }

    private function nullableStringAttribute(Model $model, string $attribute): ?string
    {
        $value = $model->getAttribute($attribute);

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    private function resolveAccessibleModel(string $modelClass, string $id, string $message): Model
    {
        if (method_exists($modelClass, 'ownerScopeConfig')) {
            $config = $modelClass::ownerScopeConfig();

            if ($config->enabled) {
                /** @var TModel $model */
                $model = OwnerWriteGuard::findOrFailForOwner(
                    $modelClass,
                    $id,
                    OwnerContext::CURRENT,
                    $config->includeGlobal,
                    $message,
                );

                return $model;
            }
        }

        $model = $modelClass::query()->whereKey($id)->first();

        if (! $model instanceof Model) {
            throw new InvalidArgumentException($message);
        }

        return $model;
    }
}
