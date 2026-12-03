<?php

declare(strict_types=1);

namespace AIArmada\Chip\Drivers;

use AIArmada\Chip\Contracts\ChipSendTransport;
use AIArmada\Chip\Drivers\Http\BaseHttpClient;
use AIArmada\Chip\Exceptions\ChipApiException;
use AIArmada\Chip\Exceptions\ChipRateLimitException;
use AIArmada\Chip\Exceptions\ChipValidationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class ChipSendClient extends BaseHttpClient implements ChipSendTransport
{
    /**
     * @param  array<string, mixed>  $retryConfig
     */
    public function __construct(
        protected string $apiKey,
        protected string $apiSecret,
        protected string $environment = 'sandbox',
        protected string $baseUrl = '',
        protected int $timeout = 30,
        protected array $retryConfig = []
    ) {
        parent::__construct($timeout, $retryConfig);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $endpoint): array
    {
        return $this->request('GET', $endpoint);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function post(string $endpoint, array $data = []): array
    {
        return $this->request('POST', $endpoint, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function put(string $endpoint, array $data = []): array
    {
        return $this->request('PUT', $endpoint, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function patch(string $endpoint, array $data = []): array
    {
        return $this->request('PATCH', $endpoint, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $endpoint): array
    {
        return $this->request('DELETE', $endpoint);
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function assertConfigured(): void
    {
        if (mb_trim($this->apiKey) === '' || mb_trim($this->apiSecret) === '') {
            throw new ChipApiException('CHIP Send API credentials are not configured. Set CHIP_SEND_API_KEY and CHIP_SEND_API_SECRET.');
        }
    }

    protected function resolveBaseUrl(): string
    {
        if (! empty($this->baseUrl)) {
            return $this->baseUrl;
        }

        $baseUrls = [
            'sandbox' => 'https://staging-api.chip-in.asia/api',
            'production' => 'https://api.chip-in.asia/api',
        ];

        if (! array_key_exists($this->environment, $baseUrls)) {
            throw new InvalidArgumentException(sprintf(
                'CHIP Send environment [%s] must be sandbox or production.',
                $this->environment,
            ));
        }

        return $baseUrls[$this->environment];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    protected function sendRequest(string $method, string $url, array $data, array $headers = []): Response
    {
        $epoch = time();
        $checksum = $this->generateChecksum($epoch);

        $defaultHeaders = [
            'Authorization' => "Bearer {$this->apiKey}",
            'epoch' => (string) $epoch,
            'checksum' => $checksum,
        ];

        return Http::withHeaders(array_merge($this->defaultHeaders(), $defaultHeaders, $headers))
            ->timeout($this->timeout)
            ->send($method, $url, [
                'json' => $data,
            ]);
    }

    protected function generateChecksum(int $epoch): string
    {
        return hash_hmac('sha512', (string) $epoch . $this->apiKey, $this->apiSecret);
    }

    protected function handleFailedResponse(Response $response): never
    {
        $statusCode = $response->status();

        if ($statusCode === 429) {
            $retryAfter = $this->retryAfterSeconds($response);

            if ($this->loggingEnabled()) {
                $decoded = $response->json();

                Log::channel($this->logChannel())->warning('CHIP API rate limited', [
                    'retry_after' => $retryAfter,
                    'source' => 'server',
                    'response_data' => $this->maskSensitiveData(is_array($decoded) ? $decoded : []),
                ]);
            }

            throw new ChipRateLimitException($retryAfter);
        }

        $responseData = ChipApiException::normalizeErrorData($response->json());
        $allError = ChipApiException::extractAllError($responseData);
        $message = $responseData['message'] ?? $responseData['error'] ?? $allError['message'] ?? "API request failed with status {$statusCode}";

        if ($statusCode === 400) {
            throw new ChipValidationException($message, $responseData, $statusCode);
        }

        if ($allError !== null && $allError['code'] !== null && ! isset($responseData['code'])) {
            $responseData['code'] = $allError['code'];
        }

        throw new ChipApiException($message, $statusCode, $responseData);
    }

    protected function requestLogMessage(): string
    {
        return 'CHIP Send API Request';
    }

    protected function responseLogMessage(): string
    {
        return 'CHIP Send API Response';
    }
}
