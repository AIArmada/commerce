<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

final class BatchRateLimiter
{
    protected int $maxAttempts = 10;

    protected int $decaySeconds = 60;

    protected string $keyPrefix = 'shipping';

    public static function make(): static
    {
        return new static;
    }

    public static function forCarrier(string $carrierCode): static
    {
        return static::make()
            ->keyPrefix("shipping:{$carrierCode}")
            ->maxAttempts(10)
            ->decaySeconds(60);
    }

    /**
     * Execute within the rate budget without blocking the request.
     *
     * @template TKey of array-key
     * @template TValue
     * @template TResult
     *
     * @param  iterable<TKey, TValue>  $items
     * @param  Closure(TValue, TKey): TResult  $callback
     * @return array<TKey, array{success: bool, result?: TResult, error?: string}>
     */
    public function execute(iterable $items, Closure $callback, ?string $operationKey = null): array
    {
        $results = [];
        $key = $this->buildKey($operationKey);

        foreach ($items as $itemKey => $item) {
            if (RateLimiter::tooManyAttempts($key, $this->maxAttempts)
                || RateLimiter::hit($key, $this->decaySeconds) > $this->maxAttempts) {
                $retryAfter = RateLimiter::availableIn($key);
                $results[$itemKey] = [
                    'success' => false,
                    'error' => "Rate limit exceeded. Retry after {$retryAfter} seconds.",
                ];

                continue;
            }

            try {
                $results[$itemKey] = ['success' => true, 'result' => $callback($item, $itemKey)];
            } catch (Throwable $e) {
                $results[$itemKey] = ['success' => false, 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    public function maxAttempts(int $attempts): static
    {
        $this->maxAttempts = max(1, $attempts);

        return $this;
    }

    public function decaySeconds(int $seconds): static
    {
        $this->decaySeconds = max(1, $seconds);

        return $this;
    }

    public function keyPrefix(string $prefix): static
    {
        $this->keyPrefix = $prefix;

        return $this;
    }

    protected function buildKey(?string $operation): string
    {
        $parts = [$this->keyPrefix, 'bulk'];

        if ($operation !== null) {
            $parts[] = $operation;
        }

        $parts[] = $this->ownerSegment();

        return implode(':', $parts);
    }

    protected function ownerSegment(): string
    {
        if (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerScopeKey::GLOBAL;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Shipment batch rate limiting requires an owner context.');

        return OwnerScopeKey::forOwner($owner);
    }
}
