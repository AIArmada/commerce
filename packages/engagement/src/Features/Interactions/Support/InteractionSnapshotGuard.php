<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class InteractionSnapshotGuard
{
    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $allowedTypes
     */
    public static function subject(Model $actor, Model $record, array $row, string $actorPrefix, string $subjectPrefix, array $allowedTypes, string $contract): ?Model
    {
        $identity = EngagementModelGuard::assertWritableIdentity($actor, 'actor');
        $type = $row[$subjectPrefix . '_type'] ?? null;
        $id = $row[$subjectPrefix . '_id'] ?? null;

        if (($row[$actorPrefix . '_type'] ?? null) !== $identity['type']
            || ($row[$actorPrefix . '_id'] ?? null) !== $identity['id']
            || ! is_string($row['id'] ?? null) || ! Str::isUuid($row['id'])
            || ! is_string($type) || ! in_array($type, $allowedTypes, true)
            || ! is_string($id) || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid interaction snapshot identity.');
        }

        self::assertOwner($record, $row);

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true) || ! is_a($class, $contract, true)) {
            throw new InvalidArgumentException('Invalid interaction snapshot target.');
        }

        $subject = (new $class)->newQuery()->whereKey($id)->first();

        if ($subject === null) {
            return null;
        }

        if ($subject->getMorphClass() !== $type || $subject->getConnection() !== $actor->getConnection()) {
            throw new InvalidArgumentException('Invalid interaction snapshot target.');
        }

        EngagementModelGuard::assertWritableIdentity($subject, 'subject');

        return $subject;
    }

    /** @param array<string, mixed> $row */
    public static function assertOwner(Model $record, array $row): void
    {
        $config = OwnerScopeConfigFactory::forModelClass($record::class);

        if (! $config->enabled) {
            return;
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        if (($row[$config->ownerTypeColumn] ?? null) !== $owner?->getMorphClass()
            || ($row[$config->ownerIdColumn] ?? null) !== ($owner === null ? null : (string) $owner->getKey())) {
            throw new InvalidArgumentException('Interaction snapshot belongs to a different owner.');
        }
    }
}
