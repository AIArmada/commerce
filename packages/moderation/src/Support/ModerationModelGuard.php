<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ModerationModelGuard
{
    public function validateTarget(Model $model, bool $lockForUpdate = false): void
    {
        if (! $model->exists || $model->getKey() === null) {
            throw new InvalidArgumentException('Moderation requires a persisted target or actor.');
        }

        $this->resolveModel($model, (string) $model->getKey(), $lockForUpdate);
    }

    public function validateActor(Model $actor): void
    {
        $this->assertAllowedActor($actor::class, $actor->getMorphClass());
        $this->validateTarget($actor);
    }

    public function resolveActor(?string $id, ?string $type): ?Model
    {
        if ($id === null && $type === null) {
            return null;
        }

        if ($id === null || $type === null || mb_trim($id) === '' || mb_trim($type) === '') {
            throw new InvalidArgumentException('Both moderation actor ID and type are required.');
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException('Invalid moderation actor type.');
        }

        $this->assertAllowedActor($class, $type);

        return $this->resolveModel(new $class, $id);
    }

    private function resolveModel(Model $model, string $id, bool $lockForUpdate = false): Model
    {
        if (in_array(HasUuids::class, class_uses_recursive($model), true) && ! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel($model::class, $id);
        }

        $query = $model->newQuery();
        $scoped = method_exists($model, 'ownerScopeConfig') || method_exists($model, 'scopeForOwner');

        if ($scoped) {
            $config = OwnerScopeConfigFactory::forModelClass($model::class);

            if ($config->enabled) {
                $owner = OwnerContext::resolveConfigured($config);
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query = OwnerQuery::applyToEloquentBuilder(
                    $query->withoutGlobalScope(OwnerScope::class),
                    $owner,
                    false,
                    $config->ownerTypeColumn,
                    $config->ownerIdColumn,
                );
            } else {
                $scoped = false;
            }
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $record = $query->whereKey($id)->first();

        if ($record instanceof Model) {
            return $record;
        }

        if ($scoped) {
            throw new AuthorizationException('Referenced record is not accessible in the current owner scope.');
        }

        throw (new ModelNotFoundException)->setModel($model::class, $id);
    }

    /** @param array<array-key, mixed>|null $metadata */
    public function validatePayload(?string $notes, ?array $metadata): void
    {
        if ($notes !== null && mb_strlen($notes) > 10000) {
            throw new InvalidArgumentException('Moderation notes must not exceed 10000 characters.');
        }

        if ($metadata === null) {
            return;
        }

        if (count($metadata) > 50) {
            throw new InvalidArgumentException('Moderation metadata must not exceed 50 entries.');
        }

        $encoded = json_encode($metadata);

        if ($encoded === false || mb_strlen($encoded, '8bit') > 65535) {
            throw new InvalidArgumentException('Moderation metadata must not exceed 65535 bytes.');
        }
    }

    private function assertAllowedActor(string $class, string $type): void
    {
        /** @var list<string> $allowed */
        $allowed = config('moderation.actors.allowed_types', []);

        if ($allowed !== [] && ! in_array($class, $allowed, true) && ! in_array($type, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('The actor type [%s] is not allowed to moderate.', $type));
        }
    }
}
