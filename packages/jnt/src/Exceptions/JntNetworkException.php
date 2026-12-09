<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Exceptions;

use Throwable;

final class JntNetworkException extends JntException
{
    public function __construct(
        string $message,
        public readonly ?string $endpoint = null,
        public readonly ?int $httpStatus = null,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, null, null, $code, $previous);
    }

    public static function connectionFailed(string $endpoint, Throwable $previous): self
    {
        return new self(
            message: 'Failed to connect to J&T API endpoint: ' . $endpoint,
            endpoint: $endpoint,
            previous: $previous
        );
    }

    public static function timeout(string $endpoint, int $seconds): self
    {
        return new self(
            message: sprintf('Request to %s timed out after %d seconds', $endpoint, $seconds),
            endpoint: $endpoint
        );
    }

    public static function serverError(string $endpoint, int $httpStatus, mixed $response = null): self
    {
        return new self(
            message: sprintf('J&T API server error (HTTP %d) at %s', $httpStatus, $endpoint),
            endpoint: $endpoint,
            httpStatus: $httpStatus
        );
    }

    public static function clientError(string $endpoint, int $httpStatus, mixed $response = null): self
    {
        return new self(
            message: sprintf('J&T API client error (HTTP %d) at %s', $httpStatus, $endpoint),
            endpoint: $endpoint,
            httpStatus: $httpStatus
        );
    }

    public static function dnsResolutionFailed(string $host): self
    {
        return new self(
            message: 'Failed to resolve DNS for J&T API host: ' . $host,
            endpoint: $host
        );
    }

    public static function sslError(string $endpoint, string $reason): self
    {
        return new self(
            message: sprintf('SSL/TLS error connecting to %s: %s', $endpoint, $reason),
            endpoint: $endpoint
        );
    }

    public static function proxyError(string $endpoint, string $reason): self
    {
        return new self(
            message: sprintf('Proxy error connecting to %s: %s', $endpoint, $reason),
            endpoint: $endpoint
        );
    }

    public static function tooManyRedirects(string $endpoint, int $count): self
    {
        return new self(
            message: sprintf('Too many redirects (%d) when connecting to %s', $count, $endpoint),
            endpoint: $endpoint
        );
    }
}
