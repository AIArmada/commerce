<?php

declare(strict_types=1);

namespace AIArmada\Chip\Health;

use AIArmada\CommerceSupport\Health\CommerceHealthCheck;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Checks\Result;
use Throwable;

class ChipGatewayCheck extends CommerceHealthCheck
{
    public ?string $name = 'CHIP Payment Gateway';

    protected string $endpoint = 'https://gate.chip-in.asia/api/v1/';

    protected int $timeout = 10;

    public function endpoint(string $endpoint): self
    {
        $this->endpoint = $endpoint;

        return $this;
    }

    public function timeout(int $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    protected function performCheck(): Result
    {
        $apiKey = config('chip.collect.api_key');

        if (empty($apiKey)) {
            return $this->warning('CHIP credentials not configured');
        }

        try {
            $response = Http::timeout($this->timeout)
                ->withToken($apiKey)
                ->get($this->endpoint . 'account/json/balance/');

            if ($response->successful()) {
                return $this->success('CHIP gateway is operational', [
                    'response_time_ms' => $response->handlerStats()['total_time'] ?? null,
                ]);
            }

            return $this->failure("CHIP API returned status {$response->status()}", [
                'status_code' => $response->status(),
            ]);
        } catch (Throwable $e) {
            return $this->failure('Failed to connect to CHIP gateway: ' . $e->getMessage());
        }
    }
}
