<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerScopeIdentifiable;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;

describe('OwnerCache', function (): void {
    beforeEach(function (): void {
        Cache::flush();
    });

    it('round trips numbers and literal cache marker arrays without changing their types', function (mixed $value): void {
        expect(OwnerCache::get(null, 'round-trip', $value))->toBe($value);

        OwnerCache::put(null, 'round-trip', $value, 60);

        expect(OwnerCache::get(null, 'round-trip'))->toBe($value)
            ->and(OwnerCache::remember(null, 'round-trip', 60, fn () => 'miss'))->toBe($value);
    })->with([
        [0],
        [12.5],
        ['0012'],
        [['__aiarmada_owner_cache_number__' => 42]],
        [['__aiarmada_owner_cache_null__' => true]],
    ]);

    it('builds owner-scoped cache keys', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'test-owner';
            }

            public function getKey(): mixed
            {
                return '123';
            }
        };

        $key = OwnerCache::key($owner, 'cart.summary');

        expect($key)->toStartWith('owner:')
            ->and($key)->toContain(':cart.summary')
            ->and($key)->toMatch('/^owner:[a-f0-9]{64}:v[0-9A-HJKMNP-TV-Z]{26}:cart\.summary$/');
    });

    it('builds global cache keys for null owner', function (): void {
        $key = OwnerCache::key(null, 'config.defaults');

        expect($key)->toBe('owner:' . OwnerScopeKey::GLOBAL . ':v' . OwnerCache::version(null) . ':config.defaults');
    });

    it('rejects empty logical keys', function (): void {
        expect(fn () => OwnerCache::key(null, ''))
            ->toThrow(InvalidArgumentException::class, 'cannot be empty');
    });

    it('rejects keys with colons', function (): void {
        expect(fn () => OwnerCache::key(null, 'cart:items'))
            ->toThrow(InvalidArgumentException::class, 'cannot contain colons');
    });

    it('rejects objects that are not owner-scope compatible', function (): void {
        expect(fn () => OwnerCache::key(new stdClass, 'cart.summary'))
            ->toThrow(TypeError::class);
    });

    it('stores and retrieves owner-scoped cache values', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-123';
            }
        };

        OwnerCache::put($owner, 'user.theme', 'dark', now()->addHour());

        expect(OwnerCache::get($owner, 'user.theme'))->toBe('dark');
    });

    it('returns default when owner-scoped key not found', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-456';
            }
        };

        $result = OwnerCache::get($owner, 'nonexistent', 'default-value');

        expect($result)->toBe('default-value');
    });

    it('remembers values with callback', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-789';
            }
        };

        $callCount = 0;

        $value1 = OwnerCache::remember($owner, 'expensive', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return 'expensive-result';
        });

        $value2 = OwnerCache::remember($owner, 'expensive', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return 'should-not-run';
        });

        expect($value1)->toBe('expensive-result')
            ->and($value2)->toBe('expensive-result')
            ->and($callCount)->toBe(1);
    });

    it('does not retry a callback that throws its own lock timeout', function (): void {
        config()->set('cache.default', 'array');
        $calls = 0;

        $callback = function () use (&$calls): never {
            $calls++;

            throw new LockTimeoutException;
        };

        expect(fn () => OwnerCache::remember(null, 'callback-timeout', 60, $callback))->toThrow(LockTimeoutException::class);

        expect($calls)->toBe(1)
            ->and(OwnerCache::remember(null, 'callback-timeout', 60, fn (): string => 'recovered'))->toBe('recovered');
    });

    it('isolates cached query counts by bindings and bypasses uncommitted data', function (): void {
        $configuration = PostgresTestDatabase::configuration();
        $connection = new PostgresConnection((new PostgresConnector)->connect($configuration), $configuration['database'], '', $configuration);
        $connection->statement('CREATE TEMPORARY TABLE cache_probe (kind VARCHAR(20))');
        $connection->table('cache_probe')->insert([['kind' => 'a'], ['kind' => 'b'], ['kind' => 'b']]);

        $a = $connection->table('cache_probe')->where('kind', 'a');
        $b = $connection->table('cache_probe')->where('kind', 'b');

        expect(OwnerCache::rememberQueryCount(null, 'query-count', 60, $a))->toBe(1)
            ->and(OwnerCache::rememberQueryCount(null, 'query-count', 60, $b))->toBe(2);

        $connection->beginTransaction();

        try {
            $connection->table('cache_probe')->insert(['kind' => 'a']);

            expect(OwnerCache::rememberQueryCount(null, 'query-count', 60, $a))->toBe(2);
        } finally {
            $connection->rollBack();
        }

        expect(OwnerCache::rememberQueryCount(null, 'query-count', 60, $a))->toBe(1);
    });

    it('returns a legitimately cached null without re-running the callback', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-null-value';
            }
        };

        $callCount = 0;

        $value1 = OwnerCache::remember($owner, 'nullable', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return null;
        });

        $value2 = OwnerCache::remember($owner, 'nullable', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return 'should-not-run';
        });

        expect($value1)->toBeNull()
            ->and($value2)->toBeNull()
            ->and($callCount)->toBe(1);
    });

    it('caches null on a serializing store when serializable_classes is false', function (): void {
        config()->set('cache.serializable_classes', false);
        $repository = Cache::repository(new ArrayStore(serializesValues: true, serializableClasses: false));
        Cache::extend('owner-cache-serializing', fn (): Repository => $repository);
        config()->set('cache.stores.owner-cache-serializing', ['driver' => 'owner-cache-serializing']);
        config()->set('cache.default', 'owner-cache-serializing');

        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-serializing-null';
            }
        };

        OwnerCache::put($owner, 'explicit-null', null, now()->addHour());

        expect(OwnerCache::get($owner, 'explicit-null', 'missing'))->toBeNull();

        $calls = 0;
        $first = OwnerCache::remember($owner, 'remembered-null', now()->addHour(), function () use (&$calls): null {
            $calls++;

            return null;
        });
        $second = OwnerCache::remember($owner, 'remembered-null', now()->addHour(), function () use (&$calls): string {
            $calls++;

            return 'should-not-run';
        });

        expect($first)->toBeNull()
            ->and($second)->toBeNull()
            ->and($calls)->toBe(1);
    });

    it('degrades to an unguarded rebuild when the driver cannot lock', function (): void {
        $repository = Cache::repository(new OwnerCacheLocklessStore(new ArrayStore));

        Cache::extend('owner-cache-lockless', fn (): Repository => $repository);

        config()->set('cache.stores.owner-cache-lockless', ['driver' => 'owner-cache-lockless']);
        config()->set('cache.default', 'owner-cache-lockless');

        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-lockless';
            }
        };

        $callCount = 0;

        $value = OwnerCache::remember($owner, 'expensive', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return 'built-without-lock';
        });

        $again = OwnerCache::remember($owner, 'expensive', now()->addHour(), function () use (&$callCount) {
            $callCount++;

            return 'should-not-run';
        });

        expect($value)->toBe('built-without-lock')
            ->and($again)->toBe('built-without-lock')
            ->and($callCount)->toBe(1);
    });

    it('forgets owner-scoped cache keys', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-del';
            }
        };

        OwnerCache::put($owner, 'test.key', 'value');

        expect(OwnerCache::get($owner, 'test.key'))->toBe('value');

        OwnerCache::forget($owner, 'test.key');

        expect(OwnerCache::get($owner, 'test.key'))->toBeNull();
    });

    it('prevents cache bleed between different owners', function (): void {
        $owner1 = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-1';
            }
        };

        $owner2 = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-2';
            }
        };

        OwnerCache::put($owner1, 'config', 'value-1');
        OwnerCache::put($owner2, 'config', 'value-2');

        expect(OwnerCache::get($owner1, 'config'))->toBe('value-1')
            ->and(OwnerCache::get($owner2, 'config'))->toBe('value-2');
    });

    it('isolates global and owner caches', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-iso';
            }
        };

        OwnerCache::put(null, 'shared', 'global-value');
        OwnerCache::put($owner, 'shared', 'owner-value');

        expect(OwnerCache::get(null, 'shared'))->toBe('global-value')
            ->and(OwnerCache::get($owner, 'shared'))->toBe('owner-value');
    });

    it('forgetOwner is safe on stores without tag support', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-noop';
            }
        };

        OwnerCache::put($owner, 'shared', 'value');

        $thrown = null;

        try {
            OwnerCache::forgetOwner($owner);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeNull();
    });

    it('invalidates every owner key when the owner version bumps', function (): void {
        $owner = new class implements OwnerScopeIdentifiable
        {
            public function getMorphClass(): string
            {
                return 'store';
            }

            public function getKey(): mixed
            {
                return 'store-versioned';
            }
        };

        OwnerCache::put($owner, 'one', 'value-one');
        OwnerCache::put($owner, 'two', 'value-two');

        expect(OwnerCache::get($owner, 'one'))->toBe('value-one');

        $previous = OwnerCache::version($owner);
        OwnerCache::forgetOwner($owner);

        expect(OwnerCache::version($owner))->not->toBe($previous)
            ->and(OwnerCache::get($owner, 'one'))->toBeNull()
            ->and(OwnerCache::get($owner, 'two'))->toBeNull();
    });

    it('invalidates owner keys on a file store without tag support', function (): void {
        $path = sys_get_temp_dir() . '/owner-cache-file-test-' . uniqid();

        config()->set('cache.stores.owner-cache-file', [
            'driver' => 'file',
            'path' => $path,
        ]);
        config()->set('cache.default', 'owner-cache-file');

        try {
            $owner = new class implements OwnerScopeIdentifiable
            {
                public function getMorphClass(): string
                {
                    return 'store';
                }

                public function getKey(): mixed
                {
                    return 'store-file';
                }
            };

            OwnerCache::put($owner, 'shared', 'value');

            expect(OwnerCache::get($owner, 'shared'))->toBe('value');

            OwnerCache::forgetOwner($owner);

            expect(OwnerCache::get($owner, 'shared'))->toBeNull();
        } finally {
            (new Filesystem)->deleteDirectory($path);
        }
    });
});

final class OwnerCacheLocklessStore implements Store
{
    public function __construct(private readonly Store $store) {}

    public function get($key)
    {
        return $this->store->get($key);
    }

    public function many(array $keys)
    {
        return $this->store->many($keys);
    }

    public function put($key, $value, $seconds)
    {
        return $this->store->put($key, $value, $seconds);
    }

    public function putMany(array $values, $seconds)
    {
        return $this->store->putMany($values, $seconds);
    }

    public function increment($key, $value = 1)
    {
        return $this->store->increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->store->decrement($key, $value);
    }

    public function forever($key, $value)
    {
        return $this->store->forever($key, $value);
    }

    public function touch($key, $seconds)
    {
        return $this->store->touch($key, $seconds);
    }

    public function forget($key)
    {
        return $this->store->forget($key);
    }

    public function flush()
    {
        return $this->store->flush();
    }

    public function getPrefix()
    {
        return $this->store->getPrefix();
    }
}
