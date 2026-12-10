<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Rates\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Shipping\Data\RateQuoteData;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class RateCache
{
    private const int GENERATION_TTL = 86400;

    private const string CONFIG_GENERATION_KEY = 'shipping:rates:configuration-generation';

    /**
     * @param  list<string>  $tags
     * @param  Closure(): list<RateQuoteData>  $load
     * @return list<RateQuoteData>
     */
    public function remember(array $tags, string $key, int $ttl, Closure $load): array
    {
        $configuration = Cache::store('shipping-rate-cache')->get(self::CONFIG_GENERATION_KEY);

        if (! is_string($configuration)) {
            Cache::store('shipping-rate-cache')->add(self::CONFIG_GENERATION_KEY, (string) Str::uuid(), self::GENERATION_TTL);
            $configuration = Cache::store('shipping-rate-cache')->get(self::CONFIG_GENERATION_KEY);
        }

        if (! is_string($configuration)) {
            return $load();
        }

        $key .= ':' . $configuration;

        $generationKey = $this->generationKey($tags);
        $generation = Cache::store('shipping-rate-cache')->get($generationKey);

        if (! is_string($generation)) {
            Cache::store('shipping-rate-cache')->add($generationKey, (string) Str::uuid(), self::GENERATION_TTL);
            $generation = Cache::store('shipping-rate-cache')->get($generationKey);
        }

        if (! is_string($generation)) {
            return $load();
        }

        return array_values(Cache::store('shipping-rate-cache')->remember($key . ':' . $generation, $ttl, $load));
    }

    /** @param list<string> $tags */
    public function clear(array $tags): void
    {
        Cache::store('shipping-rate-cache')->put($this->generationKey($tags), (string) Str::uuid(), self::GENERATION_TTL);
    }

    public function invalidateConfiguration(): void
    {
        Cache::store('shipping-rate-cache')->put(self::CONFIG_GENERATION_KEY, (string) Str::uuid(), self::GENERATION_TTL);
    }

    public function invalidateOwner(?string $ownerType, string | int | null $ownerId): void
    {
        if ($ownerType === null && $ownerId === null) {
            $this->invalidateConfiguration();

            return;
        }

        $this->clear(['shipping-rates-owner-' . OwnerScopeKey::forTypeAndId($ownerType, $ownerId)]);
        $this->clear(['shipping', 'shipping:rates']);
    }

    /** @param list<string> $tags */
    private function generationKey(array $tags): string
    {
        return 'shipping:rates:generation:' . hash('sha256', implode('|', $tags));
    }

    public function forgetFailure(string $key): void
    {
        Cache::store('shipping-rate-cache')->forget($key);
    }

    public function recordFailure(string $key, int $ttl): void
    {
        $store = Cache::store('shipping-rate-cache')->getStore();

        try {
            if ($store instanceof LockProvider) {
                $store->lock($key . ':lock', 5)->block(2, function () use ($key, $ttl): void {
                    Cache::store('shipping-rate-cache')->put($key, (int) Cache::store('shipping-rate-cache')->get($key, 0) + 1, $ttl);
                });
            } else {
                Cache::store('shipping-rate-cache')->put($key, (int) Cache::store('shipping-rate-cache')->get($key, 0) + 1, $ttl);
            }
        } catch (LockTimeoutException) {
            Cache::store('shipping-rate-cache')->put($key, (int) Cache::store('shipping-rate-cache')->get($key, 0) + 1, $ttl);
        }
    }

    public function failures(string $key): int
    {
        return (int) Cache::store('shipping-rate-cache')->get($key, 0);
    }
}
