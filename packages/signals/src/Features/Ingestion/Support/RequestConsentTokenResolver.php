<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use Illuminate\Http\Request;

final class RequestConsentTokenResolver implements ConsentTokenResolver
{
    public function resolve(string $propertyId, array $payload): ?string
    {
        $request = app()->bound('request') ? app('request') : null;
        if ($request instanceof Request && $request->query->has('consent_token')) {
            return null;
        }

        $explicit = $payload['consent_token'] ?? null;

        if ($explicit === null && $request instanceof Request && $request->routeIs('signals.collect.*') && ! is_string($payload['consent_revision'] ?? null)) {
            return null;
        }

        $token = $explicit ?? ($request instanceof Request ? $request->attributes->get('signals.consent_token') : null);

        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1 ? $token : null;
    }
}
