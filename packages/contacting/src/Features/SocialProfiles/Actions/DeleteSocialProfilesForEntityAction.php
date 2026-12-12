<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use RuntimeException;

final readonly class DeleteSocialProfilesForEntityAction
{
    public function execute(Model $entity): void
    {
        $connection = (new SocialProfile)->getConnection();

        if ($entity->getConnection() !== $connection) {
            throw new LogicException('Contact cascade deletion requires a shared database connection.');
        }

        $config = SocialProfile::ownerScopeConfig();
        $columns = new OwnerTupleColumns($config->ownerTypeColumn, $config->ownerIdColumn);

        $connection->transaction(function () use ($entity, $config, $columns, $connection): void {
            app(ContactingModelReferenceGuard::class)->resolveModel($entity, connection: $connection);

            SocialProfile::withoutOwnerScope()
                ->where('socialable_type', $entity->getMorphClass())
                ->where('socialable_id', $entity->getKey())
                ->lockForUpdate()
                ->chunkById(100, function (Collection $records) use ($config, $columns): void {
                    $owners = [];

                    foreach ($records as $record) {
                        if (! $config->enabled) {
                            if (! $record->delete()) {
                                throw new RuntimeException('Contact cascade deletion was cancelled.');
                            }

                            continue;
                        }

                        $tuple = OwnerTupleParser::fromRow($record, $columns);
                        $key = serialize([$tuple->owner_type, $tuple->owner_id]);

                        if (! array_key_exists($key, $owners)) {
                            $owners[$key] = $tuple->toOwnerModelOrFail();
                        }

                        OwnerContext::withOwner($owners[$key], function () use ($record): void {
                            if (! $record->delete()) {
                                throw new RuntimeException('Contact cascade deletion was cancelled.');
                            }
                        });
                    }
                });
        });
    }

    /**
     * @param  list<string>  $entityIds
     */
    public function executeForEntities(string $morphClass, array $entityIds): void
    {
        $connection = (new SocialProfile)->getConnection();

        $connection->transaction(function () use ($morphClass, $entityIds, $connection): void {
            $guard = app(ContactingModelReferenceGuard::class);
            $ids = array_values(array_unique($entityIds));
            sort($ids);

            foreach ($ids as $id) {
                $guard->resolve($morphClass, $id, $connection);
            }

            foreach (array_chunk($ids, 200) as $chunk) {
                SocialProfile::withoutOwnerScope()
                    ->where('socialable_type', $morphClass)
                    ->whereIn('socialable_id', $chunk)
                    ->delete();
            }
        });
    }
}
