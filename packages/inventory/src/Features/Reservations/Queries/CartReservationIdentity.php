<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Queries;

use AIArmada\Cart\Cart;

final readonly class CartReservationIdentity
{
    public static function fromCart(Cart $cart): string
    {
        $id = $cart->getId();

        return $id !== null && $id !== ''
            ? (string) $id
            : self::referenceFromCart($cart);
    }

    public static function referenceFromCart(Cart $cart): string
    {
        return self::referenceFor($cart->getIdentifier(), $cart->instance());
    }

    public static function referenceFor(string $identifier, string $instance): string
    {
        return sprintf(
            '%s:%s',
            self::escapeReferencePart($identifier),
            self::escapeReferencePart($instance),
        );
    }

    private static function escapeReferencePart(string $part): string
    {
        return str_replace(['%', ':'], ['%25', '%3A'], $part);
    }
}
