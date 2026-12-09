<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Contracts\Http;

interface PinnedHttpTransport
{
    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, string>  $headers
     */
    public function sendBounded(
        string $method,
        PinnedHttpTarget $target,
        array $options = [],
        array $headers = [],
        int $connectTimeout = 3,
        int $timeout = 10,
        int $attempts = 1,
        int $retrySleepMilliseconds = 0,
        int $maxResponseBytes = 1048576,
    ): PinnedHttpResponse;
}
