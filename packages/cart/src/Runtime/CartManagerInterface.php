<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime;

use AIArmada\Cart\Cart;
use Illuminate\Database\Eloquent\Model;

interface CartManagerInterface
{
    public function getCurrentCart(): Cart;

    public function getCartInstance(string $name, ?string $identifier = null): Cart;

    public function instance(): string;

    public function setInstance(string $name): static;

    public function setIdentifier(string $identifier): static;

    public function forgetIdentifier(): static;

    public function forOwner(Model $owner): static;

    public function getOwnerType(): ?string;

    public function getOwnerId(): string | int | null;

    public function getById(string $uuid): ?Cart;

    public function swap(string $oldIdentifier, string $newIdentifier, string $instance = 'default'): bool;
}
