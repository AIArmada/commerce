<?php

declare(strict_types=1);

namespace AIArmada\Cart\Storage;

use InvalidArgumentException;

final readonly class CartRevision
{
    private function __construct(
        public ?string $cartId,
        public ?int $version,
    ) {
        if (($cartId === null) !== ($version === null)) {
            throw new InvalidArgumentException('A cart revision requires both a cart ID and a version, or neither.');
        }

        if ($version !== null && $version < 1) {
            throw new InvalidArgumentException('A cart revision version must be a positive integer.');
        }
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    public static function of(string $cartId, int $version): self
    {
        return new self($cartId, $version);
    }

    public static function fromSnapshot(CartStorageSnapshot $snapshot): self
    {
        return new self($snapshot->id, $snapshot->version);
    }

    public function isCreation(): bool
    {
        return $this->cartId === null;
    }
}
