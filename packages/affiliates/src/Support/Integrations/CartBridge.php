<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Integrations;

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionLookup;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionHistoryReader;
use AIArmada\Cart\Cart;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;

final class CartBridge
{
    private bool $available;

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct()
    {
        $this->available = \class_exists('AIArmada\\Cart\\Features\\Snapshots\\Models\\CartSnapshot') && \class_exists('AIArmada\\FilamentCart\\Resources\\CartResource');
    }

    public function warm(): void
    {
        $this->cache = [];
    }

    public function hydrateAffiliateFromCookie(Cart $cart): ?AffiliateAttributionData
    {
        if (! config('affiliates.cookies.enabled', true) || ! app()->bound('request')) {
            return null;
        }

        if (app(AttributionLookup::class)->attached($cart->getIdentifier(), $cart->instance()) !== null) {
            return null;
        }

        $cookieValue = request()->cookie(config('affiliates.cookies.name', 'affiliate_session'));

        if (! is_string($cookieValue) || $cookieValue === '') {
            return null;
        }

        return app(CartAttribution::class)->attachFromCookie($cart, $cookieValue);
    }

    public function isAvailable(): bool
    {
        return $this->available && (bool) config('filament-affiliates.integrations.filament_cart', true);
    }

    public function resolveUrl(?string $identifier, ?string $instance = null): ?string
    {
        if (! $this->isAvailable() || ! $identifier) {
            return null;
        }

        $ownerKey = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerScopeKey::forOwner(OwnerContext::resolve())
            : 'unscoped';
        $cacheKey = $identifier . '|' . ($instance ?? '') . '|' . $ownerKey;

        $url = $this->cached('urls', $cacheKey, function () use ($identifier, $instance, $cacheKey): ?string {
            if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                $hasReference = $this->cached('references', $cacheKey, fn (): bool => app(ConversionHistoryReader::class)->hasSubjectReference($identifier, $instance));

                if ($hasReference !== true) {
                    return null;
                }
            }

            $cartResourceClass = 'AIArmada\\FilamentCart\\Resources\\CartResource';
            $cartQuery = $cartResourceClass::getEloquentQuery()->where('identifier', $identifier);

            if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                $owner = OwnerContext::resolve();
                $cartQuery->forOwner($owner, false);
            }

            if ($instance) {
                $cartQuery->where('instance', $instance);
            }

            $cart = $cartQuery->latest('created_at')->first();

            if (! $cart) {
                return null;
            }

            if (! $cartResourceClass::canView($cart)) {
                return null;
            }

            return $cartResourceClass::getUrl('view', ['record' => $cart]);
        });

        return is_string($url) ? $url : null;
    }

    private function cached(string $bucket, string $key, callable $resolver): mixed
    {
        if (app()->bound('request')) {
            $attributeKey = 'affiliates.integrations.cart_bridge.' . $bucket;
            $cache = request()->attributes->get($attributeKey);
            $cache = is_array($cache) ? $cache : [];

            if (array_key_exists($key, $cache)) {
                return $cache[$key];
            }

            $value = $resolver();

            if ($value !== null && $value !== false) {
                $cache[$key] = $value;
                request()->attributes->set($attributeKey, $cache);
            }

            return $value;
        }

        if (array_key_exists($key, $this->cache[$bucket] ?? [])) {
            return $this->cache[$bucket][$key];
        }

        $value = $resolver();

        if ($value !== null && $value !== false) {
            $this->cache[$bucket][$key] = $value;
        }

        return $value;
    }
}
