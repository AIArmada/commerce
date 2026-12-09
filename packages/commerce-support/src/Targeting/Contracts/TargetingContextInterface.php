<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Targeting\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

interface TargetingContextInterface
{
    public function getCart(): mixed;

    public function getUser(): ?Model;

    public function getRequest(): ?Request;

    /**
     * Get user segments/groups.
     *
     * @return array<string>
     */
    public function getUserSegments(): array;

    public function getUserAttribute(string $attribute): mixed;

    public function isFirstPurchase(): bool;

    public function getCustomerLifetimeValue(): int;

    public function getCartValue(): int;

    public function getCartQuantity(): int;

    /**
     * Get product SKUs/IDs in cart.
     *
     * @return array<string>
     */
    public function getProductIdentifiers(): array;

    /**
     * Get categories of products in cart.
     *
     * @return array<string>
     */
    public function getProductCategories(): array;

    public function getChannel(): string;

    public function getDevice(): string;

    public function getCountry(): ?string;

    public function getReferrer(): ?string;

    public function getCurrentTime(?string $timezone = null): CarbonImmutable;

    public function getTimezone(): string;

    public function getMetadata(string $key, mixed $default = null): mixed;
}
