<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductType;
use AIArmada\Products\Enums\ProductVisibility;

final readonly class CheckoutOfferProductData
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $productSlug,
        public string $priceListSlug,
        public string $name,
        public string $description,
        public string $sku,
        public int $priceAmount,
        public string $currency,
        public string $priceListName,
        public ?string $shortDescription = null,
        public ?int $compareAmount = null,
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public array $metadata = [],
        public ?string $priceListDescription = null,
        public int $priceListPriority = 100,
        public bool $priceListIsDefault = true,
        public bool $priceListIsActive = true,
        public bool $isFeatured = true,
        public bool $isTaxable = false,
        public bool $requiresShipping = false,
        public ?bool $supportsVariants = null,
        public ?bool $tracksInventory = null,
        public ProductType $productType = ProductType::Digital,
        public ProductStatus $productStatus = ProductStatus::Active,
        public ProductVisibility $productVisibility = ProductVisibility::Individual,
        public ?int $minimumOnHand = null,
        public string $inventoryReason = 'checkout-offer-bootstrap',
        public ?string $inventoryNote = null,
    ) {}
}
