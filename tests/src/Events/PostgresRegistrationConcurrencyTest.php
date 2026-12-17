<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Exceptions\EventCapacityExceededException;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Actions\GuardEventOccurrenceDeletionAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventLanguagesAction;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventLanguage;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Actions\RegisterForFreeAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Venues\Actions\DeleteVenuesScopeDependents;
use AIArmada\Events\Features\Venues\Actions\GuardVenueSpaceDeletionAction;
use AIArmada\Events\Features\Venues\Actions\SyncVenueFacilitiesAction;
use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes sibling session bookings against the last occurrence place on PostgreSQL', function (): void {
    expect(getenv('EVENTS_POSTGRES_CONCURRENCY'))->toBe('true');

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_test_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_postgres_first' => $connection,
        'database.connections.events_postgres_second' => $connection,
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');

        $exitCode = Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]);

        expect($exitCode)->toBe(0)
            ->and($first->getDriverName())->toBe('pgsql')
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $event = Event::factory()->free()->published()->create();
            $occurrence = EventOccurrence::factory()->create([
                'event_id' => $event->id,
                'capacity' => 1,
            ]);
            [$firstSession, $secondSession] = EventSession::factory()->count(2)->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $occurrence->id,
                'capacity' => 1,
            ])->all();

            $register = app(RegisterForFreeAction::class);
            $bookFirst = fn (): array => $register->execute('session', $firstSession->id, [
                ['name' => 'First registrant'],
            ], options: ['defer_pass_issuance' => true]);
            $bookSecond = fn (): array => $register->execute('session', $secondSession->id, [
                ['name' => 'Second registrant'],
            ], options: ['defer_pass_issuance' => true]);

            $first->transaction(function () use ($bookFirst, $bookSecond): void {
                expect($bookFirst())->toHaveCount(1);

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($bookSecond)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            expect($bookSecond)->toThrow(EventCapacityExceededException::class)
                ->and(EventRegistration::query()->where('event_occurrence_id', $occurrence->id)->count())->toBe(1);
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes language and facility replacements and deletion guards on PostgreSQL', function (): void {
    expect(getenv('EVENTS_POSTGRES_CONCURRENCY'))->toBe('true');

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_sync_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_postgres_first' => $connection,
        'database.connections.events_postgres_second' => $connection,
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);
        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $venue = Venue::factory()->create();
            $event = Event::factory()->free()->published()->create();
            $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $session = EventSession::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $occurrence->id]);
            $facilities = app(SyncVenueFacilitiesAction::class);
            $languages = app(SyncEventLanguagesAction::class);

            $operations = [
                fn (): int => $facilities->handle(Venue::query()->findOrFail($venue->id), []),
                fn (): int => $languages->handle(Event::query()->findOrFail($event->id), []),
                fn (): int => $languages->handle(EventOccurrence::query()->findOrFail($occurrence->id), []),
                fn (): int => $languages->handle(EventSession::query()->findOrFail($session->id), []),
            ];

            foreach ($operations as $operation) {
                $first->transaction(function () use ($operation): void {
                    expect($operation())->toBe(0);
                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($operation)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($operation())->toBe(0);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }

            $sibling = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $guard = app(GuardEventOccurrenceDeletionAction::class);
            $first->transaction(function () use ($guard, $occurrence, $sibling): void {
                $guard->handle(EventOccurrence::query()->findOrFail($sibling->id));
                EventOccurrence::query()->whereKey($sibling->id)->delete();

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect(fn () => DB::transaction(fn () => $guard->handle(EventOccurrence::query()->findOrFail($occurrence->id))))
                        ->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect(fn () => DB::transaction(fn () => $guard->handle(EventOccurrence::query()->findOrFail($occurrence->id))))
                    ->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            $space = VenueSpace::factory()->create();
            $spaceGuard = app(GuardVenueSpaceDeletionAction::class);
            $attach = fn (): EventLocation => EventLocation::factory()->create([
                'event_id' => $event->id,
                'venue_space_id' => $space->id,
            ]);

            $first->transaction(function () use ($attach, $space, $spaceGuard): void {
                $attach();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect(fn () => DB::transaction(fn () => $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id))))
                        ->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect(fn () => DB::transaction(fn () => $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id))))
                    ->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            EventLocation::query()->where('venue_space_id', $space->id)->delete();

            $first->transaction(function () use ($attach, $space, $spaceGuard): void {
                $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id));
                VenueSpace::query()->whereKey($space->id)->delete();

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($attach)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect($attach)->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            expect($languages->handle($event, ['en', 'ms']))->toBe(2)
                ->and($languages->handle($occurrence, ['ar']))->toBe(1)
                ->and(EventLanguage::query()->where('event_id', $event->id)->count())->toBe(3);
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes attendance checkout and cancellation in both orderings on PostgreSQL', function (): void {
    expect(getenv('EVENTS_POSTGRES_CONCURRENCY'))->toBe('true');

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_attendance_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_postgres_first' => $connection,
        'database.connections.events_postgres_second' => $connection,
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0)
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $event = Event::factory()->free()->published()->create();
            $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $service = app(EventCheckInService::class);

            foreach ([true, false] as $checkoutFirst) {
                $attendance = $service->checkIn([
                    'event_id' => $event->id,
                    'event_occurrence_id' => $occurrence->id,
                    'attendance_type' => 'walk_in',
                ]);

                $checkout = fn () => $service->checkOut($attendance->id);
                $cancel = fn () => $service->cancelCheckIn($attendance->id, 'Concurrent cancellation');

                $first->transaction(function () use ($checkoutFirst, $checkout, $cancel): void {
                    $winner = $checkoutFirst ? $checkout : $cancel;
                    $contender = $checkoutFirst ? $cancel : $checkout;
                    $winner();

                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($contender)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    if ($checkoutFirst) {
                        $checkout();
                        $cancel();
                    } else {
                        expect($checkout)->toThrow(InvalidArgumentException::class, 'Only an active check-in');
                    }

                    $cancel();

                    $model = EventAttendance::query()->findOrFail($attendance->id);

                    expect($model->cancelled_at)->not->toBeNull()
                        ->and($model->logs()->where('action', 'cancelled_check_in')->count())->toBe(1)
                        ->and($model->logs()->where('action', 'checked_out')->count())->toBe($checkoutFirst ? 1 : 0)
                        ->and($model->logs()->count())->toBe($checkoutFirst ? 3 : 2);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes event status locks and cancellation in both orderings on PostgreSQL', function (): void {
    expect(getenv('EVENTS_POSTGRES_CONCURRENCY'))->toBe('true');

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_status_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_postgres_first' => $connection,
        'database.connections.events_postgres_second' => $connection,
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0)
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $catalog = app(CatalogApi::class);

            foreach ([true, false] as $allocationFirst) {
                $event = Event::factory()->free()->published()->create();
                $lock = fn (): array => DB::transaction(fn (): array => $catalog->lockEventStatuses([$event->id], spl_object_id(DB::connection())));
                $cancel = fn (): int => DB::transaction(fn (): int => Event::query()
                    ->whereKey($event->id)->update(['status' => 'cancelled']));

                $first->transaction(function () use ($allocationFirst, $lock, $cancel, $event): void {
                    if ($allocationFirst) {
                        expect($lock())->toBe([$event->id => 'published']);
                    } else {
                        expect($cancel())->toBe(1);
                    }

                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($allocationFirst ? $cancel : $lock)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    if ($allocationFirst) {
                        expect($cancel())->toBe(1);
                    }

                    expect($lock())->toBe([$event->id => 'cancelled']);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes location deletion and facility writers and preserves native commit boundaries on PostgreSQL', function (): void {
    expect(getenv('EVENTS_POSTGRES_CONCURRENCY'))->toBe('true');

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_location_' . bin2hex(random_bytes(8));
    $configuration = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_location_first' => $configuration,
        'database.connections.events_location_second' => $configuration,
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_location_first');
    $second = DB::connection('events_location_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_location_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_location_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0)
            ->and($first->transactionLevel())->toBe(0);
        $first->setTransactionManager(new DatabaseTransactionsManager);
        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first, $second): void {
            $event = Event::factory()->free()->published()->create();
            $oldOccurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $newOccurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $type = FacilityType::factory()->create();
            $location = EventLocation::factory()->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $oldOccurrence->id,
            ]);
            $attributes = [
                'event_id' => $event->id,
                'event_location_id' => $location->id,
                'facility_type_id' => $type->id,
            ];
            $facility = EventFacility::factory()->create($attributes);
            $facilityDeletions = 0;
            EventFacility::deleting(static function (EventFacility $deleting) use ($facility, &$facilityDeletions): void {
                if ($deleting->is($facility)) {
                    $facilityDeletions++;
                }
            });
            $observed = [];

            EventLocation::deleted(static function (EventLocation $deleted) use ($location, &$observed): void {
                if ($deleted->is($location)) {
                    $observed[] = $deleted->event_occurrence_id;
                }
            });

            DB::setDefaultConnection('events_location_second');

            try {
                $stale = EventLocation::query()->findOrFail($location->id);
                $staleFacility = EventFacility::query()->findOrFail($facility->id);
                $current = EventLocation::query()->findOrFail($location->id);
                $current->update(['event_occurrence_id' => $newOccurrence->id]);
            } finally {
                DB::setDefaultConnection('events_location_first');
            }

            $first->transaction(function () use ($location, $stale, $staleFacility, $attributes, $newOccurrence, &$observed, &$facilityDeletions): void {
                expect($location->delete())->toBeTrue()
                    ->and($observed)->toBe([$newOccurrence->id])
                    ->and($facilityDeletions)->toBe(1);

                DB::setDefaultConnection('events_location_second');

                try {
                    expect(fn () => $stale->delete())->toThrow(QueryException::class, '55P03')
                        ->and(fn () => $staleFacility->delete())->toThrow(QueryException::class, '55P03')
                        ->and($facilityDeletions)->toBe(1)
                        ->and(fn () => EventFacility::factory()->create($attributes))->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_location_first');
                }
            });

            DB::setDefaultConnection('events_location_second');

            try {
                expect($stale->delete())->toBeFalse()
                    ->and($staleFacility->delete())->toBeFalse()
                    ->and($facilityDeletions)->toBe(1)
                    ->and($observed)->toBe([$newOccurrence->id])
                    ->and(fn () => EventFacility::factory()->create($attributes))->toThrow(ValidationException::class)
                    ->and(EventFacility::query()->whereKey($facility)->exists())->toBeFalse();
            } finally {
                DB::setDefaultConnection('events_location_first');
            }

            $moveFrom = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $moveTo = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $moving = EventLocation::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $moveFrom->id]);
            $deleteScope = static fn (string $id): bool => DB::transaction(static function () use ($id): bool {
                $occurrence = EventOccurrence::query()->findOrFail($id);
                app(GuardEventOccurrenceDeletionAction::class)->handle($occurrence);
                app(DeleteVenuesScopeDependents::class)->deleteForScope('occurrence', $id);

                return EventOccurrence::query()->whereKey($id)->delete() === 1;
            });

            $first->transaction(function () use ($moving, $moveFrom, $moveTo, $deleteScope): void {
                expect($moving->update(['event_occurrence_id' => $moveTo->id]))->toBeTrue();

                DB::setDefaultConnection('events_location_second');

                try {
                    expect(fn () => $deleteScope($moveFrom->id))->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_location_first');
                }
            });

            DB::setDefaultConnection('events_location_second');

            try {
                expect($deleteScope($moveFrom->id))->toBeTrue()
                    ->and(EventLocation::query()->findOrFail($moving->id)->event_occurrence_id)->toBe($moveTo->id);
            } finally {
                DB::setDefaultConnection('events_location_first');
            }

            $destination = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $destinationFacility = ['event_id' => $event->id, 'event_occurrence_id' => $destination->id, 'facility_type_id' => $type->id];

            $first->transaction(function () use ($destination, $moving, $deleteScope, $destinationFacility): void {
                expect($deleteScope($destination->id))->toBeTrue();

                DB::setDefaultConnection('events_location_second');

                try {
                    $contender = EventLocation::query()->findOrFail($moving->id);
                    expect(fn () => $contender->update(['event_occurrence_id' => $destination->id]))->toThrow(QueryException::class, '55P03')
                        ->and(fn () => EventFacility::factory()->create($destinationFacility))->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_location_first');
                }
            });

            DB::setDefaultConnection('events_location_second');

            try {
                $contender = EventLocation::query()->findOrFail($moving->id);
                expect(fn () => $contender->updateQuietly(['event_occurrence_id' => $destination->id]))->toThrow(ValidationException::class)
                    ->and($contender->fresh()->event_occurrence_id)->toBe($moveTo->id)
                    ->and(fn () => EventFacility::factory()->create($destinationFacility))->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_location_first');
            }

            $beginFailure = EventLocation::factory()->create(['event_id' => $event->id]);
            $beginDependent = EventFacility::factory()->create([
                'event_id' => $event->id,
                'event_location_id' => $beginFailure->id,
                'facility_type_id' => $type->id,
            ]);
            $failBeginningLevel = 1;
            app('events')->listen(TransactionBeginning::class, static function (TransactionBeginning $beginning) use ($first, &$failBeginningLevel): void {
                if ($beginning->connection === $first && $first->transactionLevel() === $failBeginningLevel) {
                    throw new RuntimeException('Transaction beginning failed.');
                }
            });

            expect(fn () => $beginFailure->delete())->toThrow(RuntimeException::class, 'Transaction beginning failed.')
                ->and($first->transactionLevel())->toBe(0)
                ->and($beginFailure->exists)->toBeTrue()
                ->and(EventLocation::query()->whereKey($beginFailure)->exists())->toBeTrue()
                ->and(EventFacility::query()->whereKey($beginDependent)->exists())->toBeTrue();

            $failBeginningLevel = 2;
            $first->beginTransaction();

            try {
                expect(fn () => $beginFailure->delete())->toThrow(RuntimeException::class, 'Transaction beginning failed.')
                    ->and($first->transactionLevel())->toBe(1)
                    ->and($beginFailure->exists)->toBeTrue()
                    ->and(EventLocation::query()->whereKey($beginFailure)->exists())->toBeTrue()
                    ->and(EventFacility::query()->whereKey($beginDependent)->exists())->toBeTrue();
            } finally {
                $failBeginningLevel = 0;

                if ($first->transactionLevel() > 0) {
                    $first->rollBack();
                }
            }

            expect($beginFailure->delete())->toBeTrue()
                ->and($first->transactionLevel())->toBe(0)
                ->and(EventFacility::query()->whereKey($beginDependent)->exists())->toBeFalse();

            $retry = EventLocation::factory()->create(['event_id' => $event->id]);
            $afterCommitCalls = 0;
            $failBeforeCommit = true;
            EventLocation::deleted(static function (EventLocation $deleted) use ($retry, $first, &$afterCommitCalls, &$failBeforeCommit): void {
                if (! $deleted->is($retry)) {
                    return;
                }

                $first->afterCommit(static function () use (&$afterCommitCalls): void {
                    $afterCommitCalls++;

                    throw new RuntimeException('After commit failed.');
                });

                if ($failBeforeCommit) {
                    throw new RuntimeException('Before commit failed.');
                }
            });

            expect(fn () => $retry->delete())->toThrow(RuntimeException::class, 'Before commit failed.')
                ->and($afterCommitCalls)->toBe(0)
                ->and($retry->exists)->toBeTrue()
                ->and($first->transactionLevel())->toBe(0)
                ->and(EventLocation::query()->whereKey($retry)->exists())->toBeTrue();

            $failBeforeCommit = false;

            expect(fn () => $retry->delete())->toThrow(RuntimeException::class, 'After commit failed.')
                ->and($afterCommitCalls)->toBe(1)
                ->and($retry->exists)->toBeFalse()
                ->and($first->transactionLevel())->toBe(0)
                ->and(EventLocation::query()->whereKey($retry)->exists())->toBeFalse();

            $nested = EventLocation::factory()->create(['event_id' => $event->id]);
            $failNestedCommit = true;
            app('events')->listen(TransactionCommitted::class, static function (TransactionCommitted $committed) use ($first, &$failNestedCommit): void {
                if ($failNestedCommit && $committed->connection === $first && $first->transactionLevel() === 1) {
                    throw new RuntimeException('Nested commit listener failed.');
                }
            });
            $first->beginTransaction();

            try {
                expect(fn () => $nested->delete())->toThrow(RuntimeException::class, 'Nested commit listener failed.')
                    ->and($first->transactionLevel())->toBe(1)
                    ->and($nested->exists)->toBeFalse()
                    ->and(EventLocation::query()->whereKey($nested)->exists())->toBeFalse()
                    ->and($second->table($nested->getTable())->where('id', $nested->id)->exists())->toBeTrue();
            } finally {
                $failNestedCommit = false;

                if ($first->transactionLevel() > 0) {
                    $first->rollBack();
                }
            }

            expect(EventLocation::query()->whereKey($nested)->exists())->toBeTrue()
                ->and($first->transactionLevel())->toBe(0);

            $rolledBack = EventLocation::factory()->create(['event_id' => $event->id]);
            $dependent = EventFacility::factory()->create([
                'event_id' => $event->id,
                'event_location_id' => $rolledBack->id,
                'facility_type_id' => $type->id,
            ]);
            $failBeforeNativeCommit = true;
            app('events')->listen(TransactionCommitting::class, static function (TransactionCommitting $committing) use ($first, &$failBeforeNativeCommit): void {
                if ($failBeforeNativeCommit && $committing->connection === $first && $first->transactionLevel() === 1) {
                    $first->rollBack(0);

                    throw new RuntimeException('Pre-commit listener rolled back.');
                }
            });

            expect(fn () => $rolledBack->delete())->toThrow(RuntimeException::class, 'Pre-commit listener rolled back.')
                ->and($first->transactionLevel())->toBe(0)
                ->and($rolledBack->exists)->toBeTrue()
                ->and(EventLocation::query()->whereKey($rolledBack)->exists())->toBeTrue()
                ->and(EventFacility::query()->whereKey($dependent)->exists())->toBeTrue();

            $failBeforeNativeCommit = false;

            expect($rolledBack->delete())->toBeTrue()
                ->and($rolledBack->exists)->toBeFalse()
                ->and(EventFacility::query()->whereKey($dependent)->exists())->toBeFalse();
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_location_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_location_first');
    }
});
