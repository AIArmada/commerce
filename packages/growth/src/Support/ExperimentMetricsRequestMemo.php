<?php

declare(strict_types=1);

namespace AIArmada\Growth\Support;

use Illuminate\Http\Request;

final readonly class ExperimentMetricsRequestMemo
{
    /** @return array<string, mixed>|null */
    public function get(string $attribute, string $key): ?array
    {
        $request = $this->currentRequest();
        $cache = $request?->attributes->get($attribute, []);

        if (! is_array($cache)) {
            return null;
        }

        $value = $cache[$key] ?? null;

        return is_array($value) ? $value : null;
    }

    /** @param array<string, mixed> $value */
    public function put(string $attribute, string $key, array $value): void
    {
        $request = $this->currentRequest();

        if ($request === null) {
            return;
        }

        $cache = $request->attributes->get($attribute, []);
        $cache = is_array($cache) ? $cache : [];
        $cache[$key] = $value;
        $request->attributes->set($attribute, $cache);
    }

    private function currentRequest(): ?Request
    {
        if (app()->runningInConsole() || ! app()->bound('request')) {
            return null;
        }

        return request();
    }
}
