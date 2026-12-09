<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Platform;

use Akaunting\Money\Currency;

final class SignalFormOptionLists
{
    /**
     * @return array<string, string>
     */
    public static function currencies(): array
    {
        $options = [];

        foreach (Currency::getCurrencies() as $code => $details) {
            $code = mb_strtoupper((string) $code);
            $name = $details['name'] ?? null;
            $options[$code] = is_string($name) && $name !== ''
                ? $code . ' — ' . $name
                : $code;
        }

        ksort($options);

        return $options;
    }

    /**
     * @return list<string>
     */
    public static function conditionFields(): array
    {
        $fields = [
            'path',
            'url',
            'source',
            'medium',
            'campaign',
            'referrer',
            'event_name',
            'event_category',
            'active_duration_milliseconds',
            'properties.conversion_type',
            'properties.goal_slug',
            'properties.method',
            'properties.checkout.gateway',
        ];

        if (config('signals.features.monetary.enabled', true)) {
            $fields[] = 'currency';
            $fields[] = 'revenue_minor';
            $fields[] = 'refunded_minor';
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    public static function eventNames(): array
    {
        return [
            'page_view',
            'affiliate.attributed',
            'affiliate.conversion.recorded',
            'auth.login',
            'auth.registered',
            'cart.snapshot.synced',
            'cart.checkout.started',
            'cart.abandoned',
            'cart.high_value.detected',
            'cart.item.added',
            'cart.item.removed',
            'cart.cleared',
        ];
    }

    /**
     * @return list<string>
     */
    public static function eventCategories(): array
    {
        $categories = [
            'acquisition',
            'auth',
            'content',
            'conversion',
            'cart',
            'engagement',
            'page_view',
            'screen_view',
            'promotion',
        ];

        if (config('signals.features.monetary.enabled', true)) {
            $categories[] = 'revenue';
            $categories[] = 'refund';
        }

        return $categories;
    }
}
