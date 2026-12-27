<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laravel\Cashier\Cashier;
use Throwable;

final class StripePriceCatalog
{
    /**
     * Resolve normalized Stripe price metadata with a bounded cache.
     *
     * @return array{price_id: string, unit_amount: int, currency: string, interval: string, interval_count: int}|null
     */
    public static function resolve(?string $priceId): ?array
    {
        $priceId = is_string($priceId) ? mb_trim($priceId) : '';

        if ($priceId === '' || ! class_exists(Cashier::class)) {
            return null;
        }

        $cache = self::cache();
        $cacheKey = 'cashier:stripe:price:' . sha1($priceId);
        $cached = $cache?->get($cacheKey);

        if (is_array($cached)) {
            if (($cached['missing'] ?? false) === true) {
                return null;
            }

            $cachedPriceId = $cached['price_id'] ?? null;
            $cachedCurrency = $cached['currency'] ?? null;
            $cachedInterval = $cached['interval'] ?? null;

            if (is_string($cachedPriceId) && is_string($cachedCurrency) && is_string($cachedInterval)) {
                return [
                    'price_id' => $cachedPriceId,
                    'unit_amount' => max(0, (int) ($cached['unit_amount'] ?? 0)),
                    'currency' => $cachedCurrency,
                    'interval' => $cachedInterval,
                    'interval_count' => max(1, (int) ($cached['interval_count'] ?? 1)),
                ];
            }
        }

        try {
            $price = Cashier::stripe()->prices->retrieve($priceId);
            $payload = self::payload($price);
            $recurring = self::payload($payload['recurring'] ?? []);
            $unitAmount = $payload['unit_amount'] ?? null;

            if ($unitAmount === null && isset($payload['unit_amount_decimal']) && is_numeric($payload['unit_amount_decimal'])) {
                $unitAmount = (int) round((float) $payload['unit_amount_decimal']);
            }

            $resolved = [
                'price_id' => is_string($payload['id'] ?? null) && $payload['id'] !== '' ? $payload['id'] : $priceId,
                'unit_amount' => is_numeric($unitAmount) ? max(0, (int) $unitAmount) : 0,
                'currency' => mb_strtoupper(mb_trim((string) ($payload['currency'] ?? ''))),
                'interval' => is_string($recurring['interval'] ?? null) && $recurring['interval'] !== '' ? $recurring['interval'] : 'month',
                'interval_count' => max(1, (int) ($recurring['interval_count'] ?? 1)),
            ];

            $cache?->put($cacheKey, $resolved, 3600);

            return $resolved;
        } catch (Throwable) {
            $cache?->put($cacheKey, ['missing' => true], 3600);

            return null;
        }
    }

    public static function unitAmount(?string $priceId): int
    {
        return self::resolve($priceId)['unit_amount'] ?? 0;
    }

    private static function cache(): ?CacheRepository
    {
        if (! function_exists('app') || ! app()->bound('cache.store')) {
            return null;
        }

        return app('cache.store');
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            if (method_exists($value, 'toArray')) {
                $payload = $value->toArray();

                return is_array($payload) ? $payload : [];
            }

            return get_object_vars($value);
        }

        return [];
    }
}
