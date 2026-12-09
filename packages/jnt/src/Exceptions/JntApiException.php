<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Exceptions;

use Throwable;

final class JntApiException extends JntException
{
    public function __construct(
        string $message,
        ?string $errorCode = null,
        public readonly mixed $apiResponse = null,
        public readonly ?string $endpoint = null,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $errorCode, $apiResponse, $code, $previous);
    }

    public static function orderCreationFailed(string $reason, mixed $response = null): self
    {
        return new self(
            message: 'Order creation failed: ' . $reason,
            errorCode: 'ORDER_CREATE_ERROR',
            apiResponse: $response,
            endpoint: 'order/addOrder'
        );
    }

    public static function orderCancellationFailed(string $orderId, string $reason, mixed $response = null): self
    {
        return new self(
            message: sprintf('Failed to cancel order %s: %s', $orderId, $reason),
            errorCode: 'ORDER_CANCEL_ERROR',
            apiResponse: $response,
            endpoint: 'order/cancelOrder'
        );
    }

    public static function trackingFailed(string $orderId, mixed $response = null): self
    {
        return new self(
            message: 'Failed to retrieve tracking information for order ' . $orderId,
            errorCode: 'TRACKING_ERROR',
            apiResponse: $response,
            endpoint: 'logistics/trace'
        );
    }

    public static function orderQueryFailed(string $orderId, mixed $response = null): self
    {
        return new self(
            message: 'Failed to query order ' . $orderId,
            errorCode: 'ORDER_QUERY_ERROR',
            apiResponse: $response,
            endpoint: 'order/getOrders'
        );
    }

    public static function printFailed(string $orderId, string $reason, mixed $response = null): self
    {
        return new self(
            message: sprintf('Failed to print waybill for order %s: %s', $orderId, $reason),
            errorCode: 'PRINT_ERROR',
            apiResponse: $response,
            endpoint: 'order/printOrder'
        );
    }

    public static function invalidApiResponse(string $endpoint, mixed $response): self
    {
        return new self(
            message: 'Invalid API response format from ' . $endpoint,
            errorCode: 'INVALID_RESPONSE',
            apiResponse: $response,
            endpoint: $endpoint
        );
    }

    public static function rateLimitExceeded(string $endpoint, mixed $response = null): self
    {
        return new self(
            message: 'Rate limit exceeded for ' . $endpoint,
            errorCode: 'RATE_LIMIT_EXCEEDED',
            apiResponse: $response,
            endpoint: $endpoint
        );
    }

    public static function authenticationFailed(string $reason, mixed $response = null): self
    {
        return new self(
            message: 'API authentication failed: ' . $reason,
            errorCode: 'AUTH_ERROR',
            apiResponse: $response
        );
    }
}
