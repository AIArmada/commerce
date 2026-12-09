<?php

declare(strict_types=1);

namespace AIArmada\Cart\Exceptions;

final class ProductNotPurchasableException extends CartException
{
    public function __construct(
        public readonly string $productId,
        public readonly string $productName,
        public readonly string $reason,
        public readonly ?int $requestedQuantity = null,
        public readonly ?int $availableStock = null,
    ) {
        $message = sprintf(
            'Product "%s" (ID: %s) cannot be added to cart: %s',
            $productName,
            $productId,
            $reason
        );

        if ($requestedQuantity !== null && $availableStock !== null) {
            $message .= sprintf(' (requested: %d, available: %d)', $requestedQuantity, $availableStock);
        }

        parent::__construct($message);
    }

    public static function outOfStock(string $productId, string $productName, int $requested, int $available): self
    {
        return new self(
            productId: $productId,
            productName: $productName,
            reason: 'Insufficient stock',
            requestedQuantity: $requested,
            availableStock: $available
        );
    }

    public static function inactive(string $productId, string $productName): self
    {
        return new self(
            productId: $productId,
            productName: $productName,
            reason: 'Product is not available for purchase'
        );
    }

    public static function minimumNotMet(string $productId, string $productName, int $requested, int $minimum): self
    {
        return new self(
            productId: $productId,
            productName: $productName,
            reason: sprintf('Minimum quantity is %d', $minimum),
            requestedQuantity: $requested
        );
    }

    public static function maximumExceeded(string $productId, string $productName, int $requested, int $maximum): self
    {
        return new self(
            productId: $productId,
            productName: $productName,
            reason: sprintf('Maximum quantity is %d', $maximum),
            requestedQuantity: $requested
        );
    }

    public static function invalidIncrement(string $productId, string $productName, int $requested, int $increment): self
    {
        return new self(
            productId: $productId,
            productName: $productName,
            reason: sprintf('Quantity must be in increments of %d', $increment),
            requestedQuantity: $requested
        );
    }
}
