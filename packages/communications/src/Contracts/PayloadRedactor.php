<?php

declare(strict_types=1);

namespace AIArmada\Communications\Contracts;

interface PayloadRedactor
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public function redact(array $payload): array;

    /**
     * @param  array<array-key, mixed>  $request
     * @return array<array-key, mixed>
     */
    public function redactRequest(array $request): array;

    /**
     * @param  array<array-key, mixed>  $response
     * @return array<array-key, mixed>
     */
    public function redactResponse(array $response): array;

    public function redactText(?string $text): ?string;
}
