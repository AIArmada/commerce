<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceWrite;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Platform\RecipientReferenceGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class SaveRecipientPreference
{
    public function __construct(private RecipientReferenceGuard $recipients) {}

    /** @param  array<string, mixed> $attributes */
    public function create(Model $recipient, array $attributes): CommunicationPreference
    {
        $record = new CommunicationPreference;

        if ($recipient->getConnection() !== $record->getConnection()) {
            throw new InvalidArgumentException('Recipient and routing records must share a database connection.');
        }

        return $record->getConnection()->transaction(function () use ($recipient, $attributes, $record): CommunicationPreference {
            $recipient = $this->recipients->resolve($recipient, lockForUpdate: true);
            $record->fill($this->attributes($attributes));
            $record->recipient()->associate($recipient);

            $config = CommunicationPreference::ownerScopeConfig();
            if ($config->enabled && $config->autoAssignOnCreate) {
                $owner = OwnerContext::resolveConfigured($config);
                if ($owner !== null) {
                    $record->assignOwner($owner);
                }
            }

            $this->validate($record);
            $this->assertExactKeyAvailable($record);
            $this->persist($record);

            return $record;
        });
    }

    /** @param  array<string, mixed> $attributes */
    public function update(Model $recipient, CommunicationPreference $record, array $attributes): CommunicationPreference
    {
        if ($recipient->getConnection() !== $record->getConnection() || (new CommunicationPreference)->getConnection() !== $record->getConnection()) {
            throw new InvalidArgumentException('Recipient and routing records must share a database connection.');
        }

        return $record->getConnection()->transaction(function () use ($recipient, $attributes, $record): CommunicationPreference {
            $recipient = $this->recipients->resolve($recipient, lockForUpdate: true);

            if (! $record->exists || $record->getKey() === null) {
                throw new InvalidArgumentException('Routing record must be persisted.');
            }

            if (CommunicationPreference::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(CommunicationPreference::class, $record->getKey());
            }

            $locked = CommunicationPreference::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->recipient_type !== $recipient->getMorphClass() || (string) $locked->recipient_id !== (string) $recipient->getKey()) {
                throw new AuthorizationException('Routing record does not belong to this recipient.');
            }

            $locked->fill($this->attributes($attributes));

            $this->validate($locked);
            $this->assertExactKeyAvailable($locked);
            $this->persist($locked);

            return $locked;
        });
    }

    public function upsert(Model $recipient, RecipientPreferenceKey $key, RecipientPreferenceData $data): CommunicationPreference
    {
        return $this->upsertMany($recipient, [new RecipientPreferenceWrite($key, $data)])[0];
    }

    public function ensure(Model $recipient, RecipientPreferenceKey $key, RecipientPreferenceData $defaults): CommunicationPreference
    {
        return $this->ensureMany($recipient, [new RecipientPreferenceWrite($key, $defaults)])[0];
    }

    /**
     * @param  list<RecipientPreferenceWrite>  $writes
     * @return list<CommunicationPreference>
     */
    public function upsertMany(Model $recipient, array $writes): array
    {
        return $this->writeMany($recipient, $writes, false);
    }

    /**
     * @param  list<RecipientPreferenceWrite>  $writes
     * @return list<CommunicationPreference>
     */
    public function ensureMany(Model $recipient, array $writes): array
    {
        return $this->writeMany($recipient, $writes, true);
    }

    /**
     * @param  list<RecipientPreferenceWrite>  $writes
     * @return list<CommunicationPreference>
     */
    private function writeMany(Model $recipient, array $writes, bool $onlyMissing): array
    {
        $record = new CommunicationPreference;
        if ($recipient->getConnection() !== $record->getConnection()) {
            throw new InvalidArgumentException('Recipient and preferences must share a database connection.');
        }

        $byKey = [];
        foreach ($writes as $write) {
            $signature = serialize($write->key->attributes());
            if (isset($byKey[$signature])) {
                throw new InvalidArgumentException('Duplicate recipient preference key.');
            }

            $byKey[$signature] = $write;
        }

        if ($byKey === []) {
            return [];
        }

        return $record->getConnection()->transaction(function () use ($recipient, $byKey, $onlyMissing): array {
            $recipient = $this->recipients->resolve($recipient, lockForUpdate: true);
            $existing = [];
            foreach (array_chunk($byKey, 100) as $batch) {
                $records = CommunicationPreference::forOwner()
                    ->where('recipient_type', $recipient->getMorphClass())
                    ->where('recipient_id', $recipient->getKey())
                    ->where(function (Builder $query) use ($batch): void {
                        foreach ($batch as $write) {
                            $query->orWhere($write->key->attributes());
                        }
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($records as $record) {
                    $key = new RecipientPreferenceKey($record->channel, $record->category, $record->scope_type, $record->scope_key);
                    $signature = serialize($key->attributes());
                    if (isset($existing[$signature])) {
                        throw new RuntimeException('Duplicate persisted recipient preference key.');
                    }

                    $existing[$signature] = $record;
                }
            }

            $config = CommunicationPreference::ownerScopeConfig();
            $owner = $config->enabled ? OwnerContext::resolveConfigured($config) : null;
            $result = [];
            foreach ($byKey as $signature => $write) {
                $record = $existing[$signature] ?? null;

                if ($record !== null && $onlyMissing) {
                    $result[] = $record;

                    continue;
                }

                if ($record === null) {
                    $record = new CommunicationPreference;
                    $record->recipient()->associate($recipient);
                    $record->fill($write->key->attributes());
                    if ($owner !== null) {
                        $record->assignOwner($owner);
                    }
                }

                $record->fill($write->data->attributes());
                $this->validate($record);
                $this->persist($record);
                $result[] = $record;
            }

            return $result;
        });
    }

    private function persist(CommunicationPreference $record): void
    {
        if (! $record->save()) {
            throw new RuntimeException('Recipient preference save was cancelled.');
        }
    }

    private function assertExactKeyAvailable(CommunicationPreference $record): void
    {
        $key = new RecipientPreferenceKey(
            channel: $record->channel,
            category: $record->category,
            scopeType: $record->scope_type,
            scopeKey: $record->scope_key,
        );

        $config = CommunicationPreference::ownerScopeConfig();
        $ownerTypeColumn = $config->ownerTypeColumn;
        $ownerIdColumn = $config->ownerIdColumn;
        $ownerType = $record->getAttribute($ownerTypeColumn);
        $ownerId = $record->getAttribute($ownerIdColumn);

        $query = CommunicationPreference::query()->withoutOwnerScope()
            ->where('recipient_type', $record->recipient_type)
            ->where('recipient_id', $record->recipient_id);

        if ($ownerType === null && $ownerId === null) {
            $query->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);
        } elseif ($ownerType !== null && $ownerId !== null) {
            $query->where($ownerTypeColumn, $ownerType)->where($ownerIdColumn, $ownerId);
        } else {
            throw new InvalidArgumentException('Preference owner tuple must contain both type and identifier.');
        }

        if ($record->exists) {
            $query->whereKeyNot($record->getKey());
        }

        foreach ($key->attributes() as $column => $value) {
            if ($value === null) {
                $query->whereNull($column);
            } else {
                $query->where($column, $value);
            }
        }

        if ($query->exists()) {
            throw new RuntimeException('Duplicate recipient preference key.');
        }
    }

    private function validate(CommunicationPreference $record): void
    {
        if ($record->channel !== null && mb_trim($record->channel) === '') {
            throw new InvalidArgumentException('Channel must be non-empty when specified.');
        }

        if (($record->scope_type === null) !== ($record->scope_key === null)) {
            throw new InvalidArgumentException('Scope type and key must both be present or both be null.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function attributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(['channel', 'category', 'scope_type', 'scope_key', 'locale', 'timezone', 'quiet_hours_start', 'quiet_hours_end', 'quiet_hours_timezone', 'enabled_at', 'disabled_at', 'opted_in_at', 'opted_out_at', 'verified_at', 'source', 'metadata']));
    }
}
