<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

final class CartPaymentMetadata
{
    public static function cartIdKey(): string
    {
        return self::configuredKey('cashier.cart.metadata_key', 'cart_id');
    }

    public static function orderIdKey(): string
    {
        return self::configuredKey('cashier.cart.order_id_key', 'order_id');
    }

    public static function extractCartId(object $event): ?string
    {
        $id = self::metadataValue($event, self::cartIdKey());

        return is_string($id) && mb_trim($id) !== '' ? mb_trim($id) : null;
    }

    public static function extractOrderId(object $event): ?string
    {
        $id = self::metadataValue($event, self::orderIdKey());

        if (is_string($id) && mb_trim($id) !== '') {
            return mb_trim($id);
        }

        $payment = property_exists($event, 'payment') ? $event->payment : null;

        if (is_object($payment) && method_exists($payment, 'id')) {
            $paymentId = $payment->id();

            return is_string($paymentId) && mb_trim($paymentId) !== '' ? mb_trim($paymentId) : null;
        }

        return null;
    }

    private static function configuredKey(string $config, string $default): string
    {
        $key = config($config, $default);

        return is_string($key) && mb_trim($key) !== '' ? mb_trim($key) : $default;
    }

    private static function metadataValue(object $event, string $key): mixed
    {
        if (method_exists($event, 'metadata')) {
            $metadata = $event->metadata();

            return is_array($metadata) ? ($metadata[$key] ?? null) : null;
        }

        if (property_exists($event, 'payment') && is_object($event->payment) && method_exists($event->payment, 'metadata')) {
            $metadata = $event->payment->metadata();

            return is_array($metadata) ? ($metadata[$key] ?? null) : null;
        }

        return null;
    }
}
