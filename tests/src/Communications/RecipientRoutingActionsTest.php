<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Actions\ManageInboxEntries;
use AIArmada\Communications\Features\Inbox\Actions\ManageRecipientInboxLifecycle;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Actions\ManageRecipientRoutingLifecycle;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientDestination;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Actions\SyncSystemEmailDestination;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceWrite;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientRoutingSnapshot;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Models\Communication;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

final class RecipientSnapshotIntegerOwner extends Model
{
    protected $keyType = 'int';

    public function getMorphClass(): string
    {
        return 'integer-owner';
    }
}

it('routes to verified destinations ahead of unverified ones and protects recipient identity', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $action = app(SaveRecipientDestination::class);
        $verified = $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'verified@example.com',
            'verified_at' => now(),
            'is_primary' => true,
            'recipient_id' => $other->getKey(),
        ]);

        $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'unverified@example.com',
            'is_primary' => true,
        ]);

        $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'older-verified@example.com',
            'verified_at' => now()->subDay(),
            'is_primary' => true,
        ]);

        expect($verified->recipient_id)->toBe($recipient->getKey())
            ->and(app(DestinationResolver::class)->resolve($recipient, 'mail')?->destination)->toBe('verified@example.com');

        expect(fn () => $action->update($other, $verified, ['address' => 'forged@example.com']))
            ->toThrow(AuthorizationException::class);

        $preference = app(SaveRecipientPreference::class)->create($recipient, ['category' => 'marketing']);
        expect($preference->channel)->toBeNull();
        expect(fn () => app(SaveRecipientPreference::class)->update($other, $preference, ['category' => 'marketing']))
            ->toThrow(AuthorizationException::class);
    });
});

it('upserts typed preferences without changing other recipients or omitted fields', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $action = app(SaveRecipientPreference::class);
        $key = new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
        $first = $action->upsert($recipient, $key, new RecipientPreferenceData(locale: 'en', metadata: ['cadence' => 'daily']));
        $action->upsert($other, $key, new RecipientPreferenceData(locale: 'ms'));
        $updated = $action->upsert($recipient, $key, new RecipientPreferenceData(enabledAt: now()));
        expect($updated->getKey())->toBe($first->getKey())
            ->and($updated->locale)->toBe('en')
            ->and($updated->metadata)->toBe(['cadence' => 'daily'])
            ->and($action->ensure($recipient, $key, new RecipientPreferenceData(locale: 'ms'))->locale)->toBe('en');
    });
});

it('preserves manually managed email destinations when synchronizing account email', function (): void {
    $recipient = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient): void {
        $manual = app(SaveRecipientDestination::class)->create($recipient, ['channel' => 'email', 'address' => 'manual@example.com']);
        $sync = app(SyncSystemEmailDestination::class);
        $sync->handle($recipient, 'account@example.com', now());
        $sync->handle($recipient, 'new@example.com', null);
        expect($manual->fresh())->not->toBeNull();
        $sync->handle($recipient, null, null);
        expect($manual->fresh()?->address)->toBe('manual@example.com');
    });
});

it('normalizes integer owner keys without accepting missing or foreign owner identity', function (): void {
    $recipient = User::factory()->create();
    $owner = new RecipientSnapshotIntegerOwner;
    $owner->setRawAttributes(['id' => 42], true);
    $config = new OwnerScopeConfig(enabled: true);
    $guard = app(RecipientSnapshotRowGuard::class);
    $row = [
        'id' => (string) Str::uuid(),
        'recipient_type' => $recipient->getMorphClass(),
        'recipient_id' => $recipient->getKey(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => '42',
    ];

    OwnerContext::withOwner($owner, function () use ($guard, $recipient, $config, $row): void {
        expect($guard->matches($recipient, $row, $config))->toBeTrue()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => 42]), $config))->toBeTrue()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => null]), $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => '43']), $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_type' => 'foreign']), $config))->toBeFalse();
    });

    OwnerContext::withOwner(null, function () use ($guard, $recipient, $config, $row): void {
        expect($guard->matches($recipient, $row, $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_type' => null, 'owner_id' => null]), $config))->toBeTrue();
    });
});

it('restores validated recipient snapshots under strict mass assignment without restoring routing credentials', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();
    $previous = Model::preventsSilentlyDiscardingAttributes();
    Model::preventSilentlyDiscardingAttributes();

    try {
        OwnerContext::withOwner(null, function () use ($recipient, $other): void {
            $preference = app(SaveRecipientPreference::class)->upsert($recipient, new RecipientPreferenceKey, new RecipientPreferenceData(locale: 'ms'));
            $destination = app(SaveRecipientDestination::class)->create($recipient, [
                'channel' => 'email',
                'address' => 'private@example.test',
                'is_primary' => true,
            ]);
            $inbox = new NotificationInbox([
                'family' => 'system_announcement',
                'priority' => 'normal',
                'trigger' => 'manual_dispatch',
                'title' => 'Retained notification',
                'read_at' => now(),
            ]);
            $inbox->recipient()->associate($recipient);
            expect($inbox->save())->toBeTrue();

            $routing = app(ManageRecipientRoutingLifecycle::class);
            $inboxes = app(ManageRecipientInboxLifecycle::class);
            $snapshot = $routing->snapshot($recipient);
            $capture = static function (Model $account) use ($inboxes): array {
                $rows = [];
                $inboxes->snapshot($account, static function (array $batch) use (&$rows): void {
                    array_push($rows, ...$batch);
                });

                return $rows;
            };
            $inboxSnapshot = $capture($recipient);

            expect($snapshot->destinations)->toHaveCount(1)
                ->and($snapshot->destinations[0])->not->toHaveKeys(['address', 'external_id'])
                ->and($inboxSnapshot)->toHaveCount(1);

            $routing->detach($recipient);
            $inboxes->detach($recipient);
            expect($preference->fresh())->toBeNull()
                ->and($destination->fresh())->toBeNull()
                ->and($inbox->fresh())->toBeNull();

            $routing->restore($other, $snapshot);
            $inboxes->restore($other, $inboxSnapshot);
            expect($routing->snapshot($other)->basePreference)->toBeNull()
                ->and($routing->snapshot($other)->destinations)->toBeEmpty()
                ->and($capture($other))->toBeEmpty();

            $routing->restore($recipient, $snapshot);
            $uppercaseInbox = array_replace($inboxSnapshot[0], ['id' => mb_strtoupper((string) $inboxSnapshot[0]['id'])]);
            $inboxes->restore($recipient, [$uppercaseInbox, ...$inboxSnapshot]);
            $routing->restore($recipient, $snapshot);
            $inboxes->restore($recipient, [$uppercaseInbox]);

            expect($preference->fresh()?->locale)->toBe('ms')
                ->and($destination->fresh()?->recipient_id)->toBe($recipient->getKey())
                ->and($destination->fresh()?->address)->toBeNull()
                ->and($destination->fresh()?->external_id)->toBeNull()
                ->and($inbox->fresh()?->recipient_id)->toBe($recipient->getKey())
                ->and($inbox->fresh()?->title)->toBe('Retained notification')
                ->and($inbox->fresh()?->read_at)->not->toBeNull()
                ->and($routing->snapshot($recipient)->destinations)->toHaveCount(1)
                ->and($capture($recipient))->toHaveCount(1);
        });
    } finally {
        Model::preventSilentlyDiscardingAttributes($previous);
    }
});

it('serializes concurrent preference upsert and ensure without duplicate rows', function (): void {
    ExtractionRaceDatabase::run('communications', function (ExtractionRaceDatabase $race): void {
        $recipient = User::create(['name' => 'Recipient', 'email' => 'race@example.test', 'password' => 'secret']);
        $target = fn (): User => User::query()->findOrFail($recipient->getKey());
        $key = new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
        $upsert = fn () => OwnerContext::withOwner(null, fn () => app(SaveRecipientPreference::class)->upsert($target(), $key, new RecipientPreferenceData(locale: 'en')));
        $ensure = fn () => OwnerContext::withOwner(null, fn () => app(SaveRecipientPreference::class)->ensure($target(), $key, new RecipientPreferenceData(locale: 'ms')));

        $race->blocked($upsert, $ensure);
        $first = $race->onSecond($ensure);
        expect($first->locale)->toBe('en');

        $race->blocked($ensure, $upsert);
        $updated = $race->onSecond($upsert);

        expect($updated->getKey())->toBe($first->getKey())
            ->and($updated->locale)->toBe('en')
            ->and($updated->newQueryWithoutScopes()->count())->toBe(1);
    });
});

it('rejects routing updates through a different PostgreSQL connection before writing', function (): void {
    $recipient = User::factory()->create();
    $connection = $recipient->getConnection();
    config(['database.connections.routing_other' => $connection->getConfig()]);

    try {
        OwnerContext::withOwner(null, function () use ($recipient): void {
            $preferences = app(SaveRecipientPreference::class);
            $destinations = app(SaveRecipientDestination::class);
            $preference = $preferences->create($recipient, ['locale' => 'en']);
            $destination = $destinations->create($recipient, ['channel' => 'email', 'address' => 'original@example.test']);
            $otherRecipient = (clone $recipient)->setConnection('routing_other');
            $otherPreference = (clone $preference)->setConnection('routing_other');
            $otherDestination = (clone $destination)->setConnection('routing_other');

            expect(fn () => $preferences->update($recipient, $otherPreference, ['locale' => 'ms']))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => $destinations->update($recipient, $otherDestination, ['address' => 'changed@example.test']))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => $preferences->update($otherRecipient, $preference, ['locale' => 'ms']))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => $destinations->update($otherRecipient, $destination, ['address' => 'changed@example.test']))
                ->toThrow(InvalidArgumentException::class)
                ->and($preference->fresh()?->locale)->toBe('en')
                ->and($destination->fresh()?->address)->toBe('original@example.test');
        });
    } finally {
        DB::purge('routing_other');
        config(['database.connections.routing_other' => null]);
    }
});

it('batches typed preferences with bounded reads and rolls back a vetoed write', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $action = app(SaveRecipientPreference::class);
        $writes = [];

        foreach (range(1, 20) as $index) {
            $writes[] = new RecipientPreferenceWrite(new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'rule-' . $index), new RecipientPreferenceData(locale: 'en'));
        }

        $action->upsertMany($other, $writes);
        $connection = $recipient->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $created = $action->ensureMany($recipient, $writes);
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $reads = array_filter($queries, static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select'));
        expect($created)->toHaveCount(20)
            ->and(count($reads))->toBeLessThanOrEqual(4)
            ->and($action->ensureMany($recipient, $writes)[0]->getKey())->toBe($created[0]->getKey())
            ->and(fn () => $action->ensureMany($recipient, [$writes[0], $writes[0]]))->toThrow(InvalidArgumentException::class);

        Event::listen('eloquent.saving: ' . CommunicationPreference::class, static fn (CommunicationPreference $record): ?bool => $record->scope_key === 'rule-2' ? false : null);

        expect(fn () => $action->upsertMany($recipient, [
            new RecipientPreferenceWrite($writes[0]->key, new RecipientPreferenceData(locale: 'ms')),
            new RecipientPreferenceWrite($writes[1]->key, new RecipientPreferenceData(locale: 'ms')),
        ]))->toThrow(RuntimeException::class, 'Recipient preference save was cancelled.')
            ->and($created[0]->fresh()?->locale)->toBe('en');
    });
});

it('restores routing destinations with bounded reads and idempotent duplicate handling', function (): void {
    $recipient = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient): void {
        $destinations = app(SaveRecipientDestination::class);
        $routing = app(ManageRecipientRoutingLifecycle::class);

        foreach (range(1, 20) as $index) {
            $destinations->create($recipient, ['channel' => 'email', 'address' => 'destination-' . $index . '@example.test']);
        }

        $snapshot = $routing->snapshot($recipient);
        expect($snapshot->destinations)->toHaveCount(20);
        $routing->detach($recipient);

        $uppercase = array_map(static fn (array $row): array => array_replace($row, ['id' => mb_strtoupper((string) $row['id'])]), $snapshot->destinations);
        $duplicate = new RecipientRoutingSnapshot(null, [...$uppercase, ...$snapshot->destinations]);
        $connection = $recipient->getConnection();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $connection->flushQueryLog();
            $connection->enableQueryLog();

            try {
                $routing->restore($recipient, $duplicate);
                $queries = $connection->getQueryLog();
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }

            $reads = array_filter($queries, static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select'));
            expect(count($reads))->toBeLessThanOrEqual(4)
                ->and($routing->snapshot($recipient)->destinations)->toHaveCount(20);
        }
    });
});

it('captures and restores inbox history through bounded batches atomically', function (): void {
    $recipient = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient): void {
        for ($index = 0; $index < 205; $index++) {
            $inbox = new NotificationInbox([
                'family' => 'system_announcement',
                'priority' => 'normal',
                'trigger' => 'manual_dispatch',
                'title' => 'Notification ' . $index,
            ]);
            $inbox->recipient()->associate($recipient);
            expect($inbox->save())->toBeTrue();
        }

        $action = app(ManageRecipientInboxLifecycle::class);
        $chunks = [];
        $references = [];
        Event::listen('eloquent.retrieved: ' . NotificationInbox::class, static function (NotificationInbox $inbox) use (&$references): void {
            $references[] = WeakReference::create($inbox);
        });
        $autoloading = Model::isAutomaticallyEagerLoadingRelationships();
        $gcEnabled = gc_enabled();
        Model::automaticallyEagerLoadRelationships();
        gc_disable();

        try {
            $action->snapshot($recipient, static function (array $batch) use (&$chunks): void {
                $chunks[] = $batch;
            });
            expect(array_map(count(...), $chunks))->toBe([100, 100, 5])
                ->and($references)->toHaveCount(205)
                ->and(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null))->toBeEmpty();

            $references = [];
            $action->detach($recipient);
            expect($references)->toHaveCount(205)
                ->and(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null))->toBeEmpty()
                ->and(Model::isAutomaticallyEagerLoadingRelationships())->toBeTrue();
        } finally {
            Model::automaticallyEagerLoadRelationships($autoloading);
            if ($gcEnabled) {
                gc_enable();
            }
        }

        $broken = static function () use ($chunks): Generator {
            yield from $chunks[0];

            throw new RuntimeException('Snapshot read failed.');
        };

        expect(fn () => $action->restore($recipient, $broken()))->toThrow(RuntimeException::class, 'Snapshot read failed.')
            ->and(NotificationInbox::forOwner()->where('recipient_id', $recipient->getKey())->count())->toBe(0);

        $stream = static function () use ($chunks): Generator {
            foreach ($chunks as $chunk) {
                yield from $chunk;
            }
        };
        $action->restore($recipient, $stream());
        $action->restore($recipient, $stream());

        expect(NotificationInbox::forOwner()->where('recipient_id', $recipient->getKey())->count())->toBe(205);
    });
});

it('serializes inbox delivery against account removal in both orders', function (bool $deliveryFirst): void {
    ExtractionRaceDatabase::run('communications', function (ExtractionRaceDatabase $race) use ($deliveryFirst): void {
        $user = User::create(['name' => 'Recipient', 'email' => 'inbox-race@example.test', 'password' => 'secret']);
        $message = OwnerContext::withOwner(null, function (): Communication {
            $record = (new Communication)->forceFill([
                'direction' => 'internal',
                'category' => 'internal',
                'priority' => 'normal',
                'purpose' => 'inbox_race',
                'status' => 'completed',
            ]);
            $record->save();

            return $record;
        });

        $deliver = fn () => OwnerContext::withOwner(null, fn () => app(ManageInboxEntries::class)->create(
            (clone $user)->setConnection(DB::getDefaultConnection()),
            (clone $message)->setConnection(DB::getDefaultConnection()),
            NotificationFamily::SystemAnnouncement,
            NotificationPriority::Normal,
            NotificationTrigger::SystemAlert,
            'Race notification',
        ));
        $remove = fn () => OwnerContext::withOwner(null, function () use ($user): void {
            DB::transaction(function () use ($user): void {
                $recipient = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                app(ManageRecipientInboxLifecycle::class)->detach($recipient);
                DB::table('users')->where('id', $recipient->getKey())->delete();
            });
        });

        $race->blocked($deliveryFirst ? $deliver : $remove, $deliveryFirst ? $remove : $deliver);

        $race->onSecond(function () use ($deliveryFirst, $deliver, $remove, $user): void {
            if ($deliveryFirst) {
                $remove();
            } else {
                expect($deliver)->toThrow(AuthorizationException::class);
            }

            expect(DB::table('notification_inboxes')->where('recipient_id', $user->getKey())->count())->toBe(0)
                ->and(DB::table('users')->where('id', $user->getKey())->count())->toBe(0);
        });
    });
})->with([true, false]);

it('rejects a snapshot ID occupied by another recipient without consuming history', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $inbox = new NotificationInbox([
            'family' => 'system_announcement',
            'priority' => 'normal',
            'trigger' => 'manual_dispatch',
            'title' => 'Occupied notification',
        ]);
        $inbox->recipient()->associate($other);
        expect($inbox->save())->toBeTrue();
        $snapshot = array_replace($inbox->attributesToArray(), ['recipient_id' => $recipient->getKey()]);

        expect(fn () => app(ManageRecipientInboxLifecycle::class)->restore($recipient, [$snapshot]))
            ->toThrow(RuntimeException::class, 'Recipient inbox restoration conflicts with another recipient.')
            ->and($inbox->fresh()?->recipient_id)->toBe($other->getKey());
    });
});

it('rejects a destination snapshot ID occupied by another recipient and rolls back routing restoration', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $routing = app(ManageRecipientRoutingLifecycle::class);
        $preference = app(SaveRecipientPreference::class)->upsert($recipient, new RecipientPreferenceKey, new RecipientPreferenceData(locale: 'ms'));
        $destination = app(SaveRecipientDestination::class)->create($other, ['channel' => 'email', 'address' => 'occupied@example.test']);
        $snapshot = $routing->snapshot($recipient);
        $occupied = array_replace($routing->snapshot($other)->destinations[0], ['recipient_id' => $recipient->getKey()]);
        $routing->detach($recipient);

        expect(fn () => $routing->restore($recipient, new RecipientRoutingSnapshot($snapshot->basePreference, [$occupied])))
            ->toThrow(RuntimeException::class, 'Recipient destination restoration conflicts with another recipient.')
            ->and($preference->fresh())->toBeNull()
            ->and($destination->fresh()?->recipient_id)->toBe($other->getKey())
            ->and($routing->snapshot($recipient)->destinations)->toBeEmpty();
    });
});
