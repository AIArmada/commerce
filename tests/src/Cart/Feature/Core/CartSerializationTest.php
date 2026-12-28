<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Commerce\Tests\Fixtures\Models\User;

final class CartSerializationProbe
{
    public static int $wakeups = 0;

    public function __wakeup(): void
    {
        self::$wakeups++;
    }
}

it('round-trips cart identity, items, metadata, owner, and in-memory storage state', function (): void {
    $owner = User::factory()->create();
    $storage = (new InMemoryStorage)->withOwner($owner);
    $cart = new Cart($storage, 'serialized-cart', instanceName: 'checkout');

    $cart->add('sku-1', 'Widget', 1000, 2);
    $cart->setMetadata('note', 'gift');

    $restored = unserialize(serialize($cart));

    expect($restored)->toBeInstanceOf(Cart::class)
        ->and($restored->getIdentifier())->toBe('serialized-cart')
        ->and($restored->instance())->toBe('checkout')
        ->and($restored->getTotalQuantity())->toBe(2)
        ->and($restored->getMetadata('note'))->toBe('gift')
        ->and($restored->storage()->getOwnerType())->toBe($owner->getMorphClass())
        ->and($restored->storage()->getOwnerId())->toBe($owner->getKey());
});

it('does not instantiate classes embedded in a crafted serialized storage payload', function (): void {
    CartSerializationProbe::$wakeups = 0;

    $serializedStorage = serialize(new CartSerializationProbe);
    $fields = [
        'identifier' => 'crafted-cart',
        'instanceName' => 'default',
        'eventsEnabled' => true,
        'ownerType' => null,
        'ownerId' => null,
        'storage' => $serializedStorage,
    ];

    $body = '';
    foreach ($fields as $key => $value) {
        $body .= serialize($key) . serialize($value);
    }

    $payload = 'O:' . mb_strlen(Cart::class) . ':"' . Cart::class . '":' . count($fields) . ':{' . $body . '}';
    $restored = unserialize($payload, ['allowed_classes' => [Cart::class]]);

    expect($restored)->toBeInstanceOf(Cart::class)
        ->and($restored->getIdentifier())->toBe('crafted-cart')
        ->and(CartSerializationProbe::$wakeups)->toBe(0);
});
