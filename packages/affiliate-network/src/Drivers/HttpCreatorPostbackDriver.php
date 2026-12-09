<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\CreatorPostbackTransport;
use AIArmada\AffiliateNetwork\Data\CreatorPostbackResponse;
use AIArmada\CommerceSupport\Contracts\Http\PinnedHttpTarget;
use AIArmada\CommerceSupport\Contracts\Http\PinnedHttpTransport;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Support\ValidatedHttpTarget;
use Throwable;

final class HttpCreatorPostbackDriver implements CreatorPostbackTransport
{
    public function __construct(
        private readonly PublicHttpUrlGuard $urlGuard,
        private readonly PinnedHttpTransport $http,
    ) {}

    public function send(string $method, string $url, array $headers = [], ?array $body = null): CreatorPostbackResponse
    {
        try {
            $target = $this->target($this->urlGuard->validate($url));
            $method = mb_strtoupper($method);
            $options = $body !== null && $method !== 'GET' ? ['json' => $body] : [];

            $response = $this->http->sendBounded(
                method: $method,
                target: $target,
                options: $options,
                headers: $headers,
                connectTimeout: max(1, (int) config('affiliate-network.http.connect_timeout_seconds', 3)),
                timeout: max(1, (int) config('affiliate-network.http.timeout_seconds', 5)),
                attempts: max(1, (int) config('affiliate-network.http.retries', 1)),
                retrySleepMilliseconds: max(0, (int) config('affiliate-network.http.retry_sleep_ms', 150)),
                maxResponseBytes: (int) config('affiliate-network.http.max_response_bytes', 1024 * 1024),
            );

            if ($response->body === null) {
                return new CreatorPostbackResponse(false, $response->status, 'response_too_large');
            }

            return new CreatorPostbackResponse(
                $response->successful(),
                $response->status,
                $response->successful() ? null : 'http_' . $response->status,
            );
        } catch (Throwable) {
            return new CreatorPostbackResponse(false, null, 'transport_failed');
        }
    }

    private function target(ValidatedHttpTarget $validated): PinnedHttpTarget
    {
        return new PinnedHttpTarget(
            url: $validated->url,
            scheme: $validated->scheme,
            host: $validated->host,
            port: $validated->port,
            addresses: $validated->addresses,
            selectedIp: $validated->selectedIp,
            isIpLiteral: $validated->isIpLiteral,
        );
    }
}
