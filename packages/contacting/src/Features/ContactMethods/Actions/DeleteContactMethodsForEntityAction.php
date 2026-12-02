<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use RuntimeException;

final readonly class DeleteContactMethodsForEntityAction
{
    public function execute(Model $entity): void
    {
        $connection = (new ContactMethod)->getConnection();

        if ($entity->getConnection() !== $connection) {
            throw new LogicException('Contact cascade deletion requires a shared database connection.');
        }

        $config = ContactMethod::ownerScopeConfig();
        $columns = new OwnerTupleColumns($config->ownerTypeColumn, $config->ownerIdColumn);

        $connection->transaction(function () use ($entity, $config, $columns): void {
            ContactMethod::withoutOwnerScope()
                ->where('contactable_type', $entity->getMorphClass())
                ->where('contactable_id', $entity->getKey())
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
        foreach (array_chunk($entityIds, 200) as $chunk) {
            ContactMethod::withoutOwnerScope()
                ->where('contactable_type', $morphClass)
                ->whereIn('contactable_id', $chunk)
                ->delete();
        }
    }
}
