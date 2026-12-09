<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\SiteContentClient;
use AIArmada\CommerceSupport\Contracts\Http\PinnedHttpTarget;
use AIArmada\CommerceSupport\Contracts\Http\PinnedHttpTransport;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Support\ValidatedHttpTarget;
use Throwable;

final class HttpSiteContentDriver implements SiteContentClient
{
    public function __construct(
        private readonly PublicHttpUrlGuard $urlGuard,
        private readonly PinnedHttpTransport $http,
    ) {}

    public function fetch(string $domain, string $path): ?string
    {
        $domain = mb_strtolower(mb_trim($domain));
        $path = '/' . mb_ltrim($path, '/');

        if ($domain === '') {
            return null;
        }

        foreach (['https', 'http'] as $scheme) {
            try {
                $target = $this->target($this->urlGuard->validate(sprintf('%s://%s%s', $scheme, $domain, $path)));
                $response = $this->http->sendBounded(
                    method: 'GET',
                    target: $target,
                    headers: ['Accept' => 'text/html,application/xhtml+xml'],
                    connectTimeout: max(1, (int) config('affiliate-network.http.connect_timeout_seconds', 3)),
                    timeout: max(1, (int) config('affiliate-network.http.timeout_seconds', 5)),
                    attempts: max(1, (int) config('affiliate-network.http.retries', 1)),
                    retrySleepMilliseconds: max(0, (int) config('affiliate-network.http.retry_sleep_ms', 150)),
                    maxResponseBytes: (int) config('affiliate-network.http.max_response_bytes', 1024 * 1024),
                );

                if (! $response->successful()) {
                    continue;
                }

                if ($response->body !== null) {
                    return $response->body;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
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
