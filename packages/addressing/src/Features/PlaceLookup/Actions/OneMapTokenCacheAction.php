<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PlaceLookup\Actions;

use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

final readonly class OneMapTokenCacheAction
{
    private const string TOKEN_CACHE_KEY = 'aiarmada.addressing.onemap.token';

    public function get(): ?string
    {
        $cached = Cache::store('addressing-onemap')->get(self::TOKEN_CACHE_KEY);

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    public function lock(): Lock
    {
        return Cache::store('addressing-onemap')->lock(self::TOKEN_CACHE_KEY . ':lock', 15);
    }

    public function put(string $token, DateTimeInterface $ttl): void
    {
        Cache::store('addressing-onemap')->put(self::TOKEN_CACHE_KEY, $token, $ttl);
    }

    public function forget(): void
    {
        Cache::store('addressing-onemap')->forget(self::TOKEN_CACHE_KEY);
    }
}
