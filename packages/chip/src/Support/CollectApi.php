<?php

declare(strict_types=1);

namespace AIArmada\Chip\Support;

use AIArmada\Chip\Contracts\ChipCollectTransport;
use AIArmada\Chip\Exceptions\ChipValidationException;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract readonly class CollectApi
{
    public function __construct(
        protected ChipCollectTransport $client
    ) {}

    protected function assertSafePathSegment(string $value, string $field): void
    {
        if ($value !== '' && preg_match('/\A[A-Za-z0-9_-]+\z/', $value) === 1) {
            return;
        }

        throw new ChipValidationException("{$field} contains characters that are not allowed in a CHIP resource identifier.");
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function attempt(callable $operation, string $message, array $context = []): mixed
    {
        try {
            return $operation();
        } catch (Throwable $exception) {
            Log::error($message, [
                'exception' => $exception::class,
                'context_keys' => array_keys($context),
            ]);

            throw $exception;
        }
    }
}
