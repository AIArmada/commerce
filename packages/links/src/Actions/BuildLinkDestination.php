<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Links\Support\LinkAttributes;

final readonly class BuildLinkDestination
{
    /** @param array<array-key, mixed> $incomingQuery */
    public function handle(Link $link, array $incomingQuery, ?LinkClick $click = null): string
    {
        $destinationParts = explode('#', $link->destination_url, 2);
        $fragment = $destinationParts[1] ?? null;
        $queryParts = explode('?', $destinationParts[0], 2);
        $base = $queryParts[0];
        $rawQuery = $queryParts[1] ?? null;
        $segments = $rawQuery === null || $rawQuery === '' ? [] : explode('&', $rawQuery);
        $destinationKeys = [];

        foreach ($segments as $segment) {
            $key = urldecode(explode('=', $segment, 2)[0]);
            $destinationKeys[explode('[', $key, 2)[0]] = true;
        }

        $query = [];

        $defaults = is_array($link->utm_defaults) ? $link->utm_defaults : [];

        foreach (LinkAttributes::UTM_KEYS as $key) {
            if (! isset($destinationKeys[$key]) && isset($defaults[$key]) && is_string($defaults[$key]) && $defaults[$key] !== '') {
                $query[$key] = $defaults[$key];
            }
        }

        foreach ($incomingQuery as $key => $value) {
            if (
                ! is_string($key)
                || mb_strlen($key) > 100
                || preg_match('/\Autm_[A-Za-z0-9_]+\z/i', $key) !== 1
                || ! is_string($value)
                || $value === ''
                || mb_strlen($value) > 500
            ) {
                continue;
            }

            $query[$key] = $value;
        }

        foreach (LinkAttributes::CLICK_ID_KEYS as $key) {
            $incoming = $incomingQuery[$key] ?? null;

            if (is_string($incoming) && $incoming !== '' && mb_strlen($incoming) <= 500) {
                $query[$key] = $incoming;
            }
        }

        foreach (['sub1', 'sub2', 'sub3'] as $key) {
            $incoming = $incomingQuery[$key] ?? null;

            if (is_string($incoming) && $incoming !== '' && mb_strlen($incoming) <= 255) {
                $query[$key] = $incoming;
            }
        }

        $parameters = is_array($link->parameters) ? $link->parameters : [];

        foreach ($parameters as $key => $value) {
            if (is_string($key) && $key !== '' && is_string($value) && $value !== '') {
                $query[$key] = $value;
            }
        }

        if ($link->click_reference_parameter !== null) {
            $parameter = $link->click_reference_parameter;
            unset($query[$parameter]);
            $segments = array_values(array_filter($segments, static fn (string $segment): bool => explode('[', urldecode(explode('=', $segment, 2)[0]), 2)[0] !== $parameter));

            if ($click !== null && ! $click->is_bot && $click->exists && $click->link_id === $link->id) {
                $query[$parameter] = $click->id;
            }

            if ($query === []) {
                return $base . ($segments === [] ? '' : '?' . implode('&', $segments)) . ($fragment === null ? '' : '#' . $fragment);
            }
        }

        if ($query === []) {
            return $link->destination_url;
        }

        $merged = [];
        $written = [];

        foreach ($segments as $segment) {
            $key = urldecode(explode('=', $segment, 2)[0]);
            $replacement = array_key_exists($key, $query) ? $key : explode('[', $key, 2)[0];

            if (! array_key_exists($replacement, $query)) {
                $merged[] = $segment;

                continue;
            }

            if (! isset($written[$replacement])) {
                $merged[] = http_build_query([$replacement => $query[$replacement]]);
                $written[$replacement] = true;
            }
        }

        foreach ($query as $key => $value) {
            if (! isset($written[$key])) {
                $merged[] = http_build_query([$key => $value]);
            }
        }

        return $base . '?' . implode('&', $merged) . ($fragment === null ? '' : '#' . $fragment);
    }
}
