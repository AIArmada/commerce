<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Drivers\OneMap;

use AIArmada\Addressing\Contracts\PostalAddressLookup;
use AIArmada\Addressing\Exceptions\OneMapException;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Minimal client for SLA's OneMap API (search + token auth).
 *
 * Tokens are cached per endpoint and credentials until shortly before expiry.
 */
class OneMapClient implements PostalAddressLookup
{
    private const string TOKEN_CACHE_PREFIX = 'aiarmada.addressing.onemap.token:';

    private const int TOKEN_EXPIRY_BUFFER_SECONDS = 3600;

    private const int MAX_RETRY_AFTER_SECONDS = 60;

    private const int MAX_RESULT_PAGES = 100;

    /**
     * Search OneMap for an address or postcode.
     *
     * @return list<array<string, mixed>>
     *
     * @throws OneMapException
     */
    public function search(string $query): array
    {
        $query = mb_trim($query);

        if ($query === '') {
            return [];
        }

        $results = [];
        $page = 1;
        $totalPages = 1;

        while ($page <= $totalPages && $page <= self::MAX_RESULT_PAGES) {
            $response = $this->searchPage($query, $page);
            $totalPages = max(1, (int) ($response->json('totalNumPages') ?? 1));

            $rows = $response->json('results', []);

            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $results[] = $row;
                    }
                }
            }

            $page++;
        }

        return $results;
    }

    /**
     * @throws OneMapException
     */
    private function searchPage(string $query, int $page): Response
    {
        $baseUrl = $this->baseUrl();
        $email = config('addressing.onemap.email');
        $password = config('addressing.onemap.password');

        if (! is_string($email) || $email === '' || ! is_string($password) || $password === '') {
            throw new OneMapException('OneMap credentials are not configured. Set ONEMAP_EMAIL and ONEMAP_PASSWORD.');
        }

        $cacheKey = self::TOKEN_CACHE_PREFIX . hash_hmac('sha256', serialize([$baseUrl, $email]), $password);
        $token = $this->token($cacheKey, $baseUrl, $email, $password);
        $response = $this->sendSearch($query, $page, $baseUrl, $token);

        if ($response->status() === 401) {
            $token = $this->token($cacheKey, $baseUrl, $email, $password, $token);
            $response = $this->sendSearch($query, $page, $baseUrl, $token);
        }

        if ($response->status() === 401) {
            throw new OneMapException('OneMap authentication failed. Check ONEMAP_EMAIL and ONEMAP_PASSWORD.');
        }

        if (! $response->successful()) {
            throw new OneMapException(sprintf(
                'OneMap search failed with status %d.',
                $response->status(),
            ));
        }

        return $response;
    }

    /**
     * @throws OneMapException
     */
    private function sendSearch(string $query, int $page, string $baseUrl, string $token): Response
    {
        $retries = min(5, max(0, (int) config('addressing.onemap.retries', 2)));

        try {
            return $this->http()
                ->withToken($token)
                ->retry(
                    $retries + 1,
                    static fn (int $attempt, Exception $exception): int => (int) (self::retryDelaySeconds(
                        $attempt - 1,
                        $exception instanceof RequestException ? $exception->response->header('Retry-After') : null,
                    ) * 1000),
                    static fn (Throwable $exception): bool => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && ($exception->response->status() === 429 || $exception->response->serverError())),
                    throw: false,
                )
                ->get($baseUrl . '/common/elastic/search', [
                    'searchVal' => $query,
                    'returnGeom' => 'Y',
                    'getAddrDetails' => 'Y',
                    'pageNum' => $page,
                ]);
        } catch (ConnectionException $exception) {
            throw new OneMapException('OneMap search failed: ' . $exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @throws OneMapException
     */
    private function token(string $cacheKey, string $baseUrl, string $email, string $password, ?string $rejectedToken = null): string
    {
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '' && $cached !== $rejectedToken) {
            return $cached;
        }

        try {
            return Cache::lock($cacheKey . ':lock', max(15, (int) config('addressing.onemap.timeout', 10) + 5))->block(
                10,
                function () use ($cacheKey, $baseUrl, $email, $password, $rejectedToken): string {
                    $cached = Cache::get($cacheKey);

                    if (is_string($cached) && $cached !== '' && $cached !== $rejectedToken) {
                        return $cached;
                    }

                    if ($rejectedToken !== null && $cached === $rejectedToken) {
                        Cache::forget($cacheKey);
                    }

                    return $this->fetchToken($cacheKey, $baseUrl, $email, $password);
                },
            );
        } catch (LockTimeoutException $exception) {
            $cached = Cache::get($cacheKey);

            if (is_string($cached) && $cached !== '' && $cached !== $rejectedToken) {
                return $cached;
            }

            throw new OneMapException('OneMap authentication failed: token lock timed out.', previous: $exception);
        }
    }

    /**
     * @throws OneMapException
     */
    private function fetchToken(string $cacheKey, string $baseUrl, string $email, string $password): string
    {
        try {
            $response = $this->http()->post($baseUrl . '/auth/post/getToken', [
                'email' => $email,
                'password' => $password,
            ]);
        } catch (ConnectionException $exception) {
            throw new OneMapException('OneMap authentication failed: ' . $exception->getMessage(), previous: $exception);
        }

        if (! $response->successful()) {
            throw new OneMapException(sprintf(
                'OneMap authentication failed with status %d.',
                $response->status(),
            ));
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new OneMapException('OneMap authentication failed: no access token was returned.');
        }

        Cache::put($cacheKey, $token, $this->tokenTtl($response->json('expiry_timestamp')));

        return $token;
    }

    private function tokenTtl(mixed $expiryTimestamp): CarbonImmutable
    {
        $expiresAt = is_numeric($expiryTimestamp)
            ? CarbonImmutable::createFromTimestamp((int) $expiryTimestamp)
            : CarbonImmutable::now()->addDays(3);

        $cachedUntil = $expiresAt->subSeconds(self::TOKEN_EXPIRY_BUFFER_SECONDS);
        $now = CarbonImmutable::now();

        return $cachedUntil->greaterThan($now) ? $cachedUntil : $now;
    }

    public static function retryDelaySeconds(int $attempt, ?string $retryAfter): float
    {
        if ($retryAfter !== null && is_numeric(mb_trim($retryAfter))) {
            $seconds = max(0, (int) mb_trim($retryAfter));

            if ($seconds > 0) {
                return (float) min($seconds, self::MAX_RETRY_AFTER_SECONDS);
            }
        }

        return 0.2 * (2 ** $attempt);
    }

    private function baseUrl(): string
    {
        $baseUrl = config('addressing.onemap.base_url', 'https://www.onemap.gov.sg/api');

        return mb_rtrim((string) $baseUrl, '/');
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout((int) config('addressing.onemap.connect_timeout', 5))
            ->timeout((int) config('addressing.onemap.timeout', 10));
    }
}
