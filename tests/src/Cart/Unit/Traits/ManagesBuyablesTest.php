<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Contracts\BuyablePriceResolver;
use AIArmada\Cart\Data\BuyablePriceData;
use AIArmada\Cart\Exceptions\InvalidCartItemException;
use AIArmada\Cart\Exceptions\ProductNotPurchasableException;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\Buyable;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Cart\InMemoryStorage;

class CartUnitTestBuyable extends Model implements Buyable
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'cart_unit_test_buyables';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stock' => 'integer',
            'max_qty' => 'integer',
            'purchasable' => 'boolean',
        ];
    }

    public function getBuyableIdentifier(): string
    {
        return (string) $this->getKey();
    }

    public function getBuyableCatalogIdentifier(): ?string
    {
        return $this->getAttribute('catalog_id');
    }

    public function getBuyableName(): string
    {
        return (string) $this->getAttribute('name');
    }

    public function getBuyablePrice(): int
    {
        return (int) $this->getAttribute('price');
    }

    public function getBuyableCurrency(): string
    {
        return (string) $this->getAttribute('currency');
    }

    public function getBuyableStock(): ?int
    {
        return $this->getAttribute('stock');
    }

    public function canBePurchased(?int $quantity = null): bool
    {
        if (! (bool) $this->getAttribute('purchasable')) {
            return false;
        }

        if ($quantity !== null && $this->getAttribute('stock') !== null && $quantity > $this->getAttribute('stock')) {
            return false;
        }

        return true;
    }

    public function getBuyableAttributes(): array
    {
        return [
            'sku' => 'TEST-SKU',
            'weight' => 500,
            'dimensions' => ['length' => 10, 'width' => 10, 'height' => 5],
            'requires_shipping' => true,
            'is_taxable' => true,
            'tax_class' => 'standard',
        ];
    }

    public function getBuyableMinimumQuantity(): int
    {
        return (int) $this->getAttribute('min_qty');
    }

    public function getBuyableMaximumQuantity(): ?int
    {
        return $this->getAttribute('max_qty');
    }

    public function getBuyableQuantityIncrement(): int
    {
        return (int) $this->getAttribute('increment');
    }
}

final class TenantCartBuyable extends CartUnitTestBuyable
{
    use HasOwner;
    use HasOwnerScopeConfig;

    protected static bool $ownerScopeEnabled = true;

    protected static string $ownerScopeOwnerTypeColumn = 'tenant_type';

    protected static string $ownerScopeOwnerIdColumn = 'tenant_id';
}

function createTestBuyable(
    string $id = 'product-1',
    string $name = 'Test Product',
    int $price = 1000,
    ?int $stock = 100,
    int $minQty = 1,
    ?int $maxQty = null,
    int $increment = 1,
    bool $purchasable = true,
    string $currency = 'USD',
    ?string $catalogId = null,
    ?string $ownerType = null,
    string | int | null $ownerId = null,
): Buyable {
    return CartUnitTestBuyable::query()->create([
        'id' => $id,
        'name' => $name,
        'price' => $price,
        'stock' => $stock,
        'min_qty' => $minQty,
        'max_qty' => $maxQty,
        'increment' => $increment,
        'purchasable' => $purchasable,
        'currency' => $currency,
        'catalog_id' => $catalogId,
        'owner_type' => $ownerType,
        'owner_id' => $ownerId,
    ]);
}

describe('ManagesBuyables Trait', function (): void {
    beforeEach(function (): void {
        Schema::create('cart_unit_test_buyables', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('price');
            $table->integer('stock')->nullable();
            $table->integer('min_qty');
            $table->integer('max_qty')->nullable();
            $table->integer('increment');
            $table->boolean('purchasable');
            $table->string('currency');
            $table->string('catalog_id')->nullable();
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->nullableMorphs('tenant');
        });

        $this->storage = new InMemoryStorage;
        $this->cart = new Cart($this->storage, 'user-buyable');
    });

    it('adds, retrieves and removes a default-quantity buyable', function (): void {
        $buyable = createTestBuyable();

        expect($this->cart->hasBuyable($buyable))->toBeFalse();
        expect($this->cart->getBuyable($buyable))->toBeNull();

        $item = $this->cart->addBuyable($buyable);

        expect($item->id)->toBe('product-1')
            ->and($item->name)->toBe('Test Product')
            ->and($item->price)->toBe(1000)
            ->and($item->quantity)->toBe(1);

        expect($this->cart->hasBuyable($buyable))->toBeTrue();
        expect($this->cart->getBuyable($buyable)?->id)->toBe('product-1');

        $this->cart->removeBuyable($buyable);

        expect($this->cart->hasBuyable($buyable))->toBeFalse();
    });

    it('adds a buyable with explicit quantity and extra attributes', function (): void {
        $buyable = createTestBuyable();

        $item = $this->cart->addBuyable($buyable, 3, ['color' => 'red']);

        expect($item->quantity)->toBe(3)
            ->and($item->getAttribute('color'))->toBe('red')
            ->and($item->getAttribute('sku'))->toBe('TEST-SKU');
    });

    it('updates buyable quantity', function (): void {
        $buyable = createTestBuyable();
        $this->cart->addBuyable($buyable, 2);

        $this->cart->updateBuyable($buyable, 5);

        $item = $this->cart->getBuyable($buyable);
        expect($item->quantity)->toBe(5);
    });

    it('removes buyable when quantity is zero', function (): void {
        $buyable = createTestBuyable();
        $this->cart->addBuyable($buyable);

        $this->cart->updateBuyable($buyable, 0);

        expect($this->cart->hasBuyable($buyable))->toBeFalse();
    });

    it('throws when adding out of stock item', function (): void {
        $buyable = createTestBuyable(stock: 5);

        $this->cart->addBuyable($buyable, 10);
    })->throws(ProductNotPurchasableException::class);

    it('throws when adding inactive product', function (): void {
        $buyable = createTestBuyable(purchasable: false);

        $this->cart->addBuyable($buyable);
    })->throws(ProductNotPurchasableException::class);

    it('throws when below minimum quantity', function (): void {
        $buyable = createTestBuyable(minQty: 5);

        $this->cart->addBuyable($buyable, 2);
    })->throws(ProductNotPurchasableException::class);

    it('throws when above maximum quantity', function (): void {
        $buyable = createTestBuyable(maxQty: 3);

        $this->cart->addBuyable($buyable, 5);
    })->throws(ProductNotPurchasableException::class);

    it('throws when quantity increment is invalid', function (): void {
        $buyable = createTestBuyable(increment: 5);

        $this->cart->addBuyable($buyable, 7);
    })->throws(ProductNotPurchasableException::class);

    it('returns zero weight when no items have weight', function (): void {
        $this->cart->add('item-1', 'Product', 100, 1);

        $totalWeight = $this->cart->getTotalWeight();

        expect($totalWeight)->toBe(0);
    });

    it('calculates combined weight for multiple buyables', function (): void {
        $buyable1 = createTestBuyable(id: 'p1');
        $buyable2 = createTestBuyable(id: 'p2');

        $this->cart->addBuyable($buyable1, 2);
        expect($this->cart->getTotalWeight())->toBe(1000);

        $this->cart->addBuyable($buyable2, 3);

        expect($this->cart->getTotalWeight())->toBe(2500);
    });

    it('skips price refresh and validation for non-buyable items', function (): void {
        $this->cart->add('item-1', 'Regular Item', 500, 1);

        $changes = $this->cart->refreshBuyablePrices(fn () => createTestBuyable());

        expect($changes)->toBeEmpty();
        expect($this->cart->validateAllBuyables(fn () => createTestBuyable()))->toBeEmpty();
    });

    it('validates the accumulated quantity before writing a repeated add', function (): void {
        $buyable = createTestBuyable(stock: 5);

        $this->cart->addBuyable($buyable, 3);

        expect(fn () => $this->cart->addBuyable($buyable, 3))
            ->toThrow(ProductNotPurchasableException::class);

        expect($this->cart->getBuyable($buyable)?->quantity)->toBe(3);
    });

    it('validates the accumulated quantity when updating a line', function (): void {
        $buyable = createTestBuyable(stock: 5);

        $this->cart->addBuyable($buyable, 4);

        expect(fn () => $this->cart->updateBuyable($buyable, 6))
            ->toThrow(ProductNotPurchasableException::class);

        expect($this->cart->getBuyable($buyable)?->quantity)->toBe(4);

        $this->cart->updateBuyable($buyable, 5);

        expect($this->cart->getBuyable($buyable)?->quantity)->toBe(5);
    });

    it('keeps distinct line identities while summing the same merchandise stock', function (): void {
        $buyable = createTestBuyable(stock: 5, catalogId: 'catalog-1');

        $this->cart->addBuyable($buyable, 2, [], 'ticket-a');
        $this->cart->addBuyable($buyable, 1, [], 'ticket-b');

        expect($this->cart->get('ticket-a')?->quantity)->toBe(2)
            ->and($this->cart->get('ticket-b')?->quantity)->toBe(1)
            ->and($this->cart->countItems())->toBe(2);

        expect(fn () => $this->cart->addBuyable($buyable, 3, [], 'ticket-b'))
            ->toThrow(ProductNotPurchasableException::class);

        expect($this->cart->get('ticket-b')?->quantity)->toBe(1);
    });

    it('sums individually purchased merchandise with ticket-attached merchandise', function (): void {
        $buyable = createTestBuyable(stock: 5);

        $this->cart->addBuyable($buyable, 2);
        $this->cart->addBuyable($buyable, 3, ['bundle_parent_line_id' => 'ticket-1'], 'ticket-bundle:ticket-1:test:product-1');

        expect($this->cart->getTotalQuantity())->toBe(5);

        expect(fn () => $this->cart->addBuyable($buyable, 1))
            ->toThrow(ProductNotPurchasableException::class);
    });

    it('rejects a buyable whose currency differs from the cart currency', function (): void {
        $buyable = createTestBuyable(currency: 'MYR');

        expect(fn () => $this->cart->addBuyable($buyable))
            ->toThrow(InvalidCartItemException::class, 'currency');
    });

    it('checks custom owner columns on buyable writes and associated model reads', function (): void {
        config(['cart.owner.enabled' => true, 'cart.owner.include_global' => true]);
        $owner = (new User)->forceFill(['id' => fake()->uuid()]);
        $storage = (new InMemoryStorage)->withOwner($owner);
        $cart = new Cart($storage, 'tenant-cart');
        $base = createTestBuyable();
        $base->forceFill(['tenant_type' => $owner->getMorphClass(), 'tenant_id' => $owner->getKey()])->save();
        $buyable = TenantCartBuyable::withoutOwnerScope()->findOrFail($base->getKey());

        $cart->addBuyable($buyable);
        expect($cart->get('product-1')?->associatedModel)->toBeInstanceOf(TenantCartBuyable::class);

        $base->forceFill(['tenant_id' => fake()->uuid()])->save();
        $foreign = TenantCartBuyable::withoutOwnerScope()->findOrFail($base->getKey());
        $partial = clone $foreign;
        unset($partial->tenant_type, $partial->tenant_id);

        expect((new Cart($storage, 'tenant-cart'))->get('product-1')?->associatedModel)->toBeNull()
            ->and(fn () => $cart->addBuyable($foreign))->toThrow(InvalidCartItemException::class, 'owner')
            ->and(fn () => $cart->addBuyable($partial))->toThrow(InvalidCartItemException::class, 'owner');
    });

    it('rejects a buyable owned by another owner when cart owner mode is enabled', function (): void {
        config()->set('cart.owner.enabled', true);

        $owner = new User;
        $owner->forceFill(['id' => 'owner-a']);
        $storage = (new InMemoryStorage)->withOwner($owner);
        $cart = new Cart($storage, 'owner-scoped-cart');

        $buyable = createTestBuyable(
            ownerType: $owner->getMorphClass(),
            ownerId: 'owner-b',
        );

        expect(fn () => $cart->addBuyable($buyable))
            ->toThrow(InvalidCartItemException::class, 'owner');
    });

    it('stores canonical line attributes and quotes through the pricing seam', function (): void {
        app()->instance(BuyablePriceResolver::class, new class implements BuyablePriceResolver
        {
            public function resolve(Buyable $buyable, int $quantity, array $context = []): BuyablePriceData
            {
                return new BuyablePriceData(
                    unitPrice: 900,
                    currency: 'USD',
                    originalUnitPrice: 1000,
                    discountAmount: 100,
                    discountSource: 'test',
                );
            }
        });

        $buyable = createTestBuyable(stock: 5, catalogId: 'catalog-1');

        $item = $this->cart->addBuyable($buyable, 2, ['bundle_source' => 'ticket_type:t1'], 'ticket-bundle:t1');

        expect($item->price)->toBe(900)
            ->and($item->quantity)->toBe(2)
            ->and($item->getAttribute('purchasable_id'))->toBe('product-1')
            ->and($item->getAttribute('catalog_id'))->toBe('catalog-1')
            ->and($item->getAttribute('variant_id'))->toBe('product-1')
            ->and($item->getAttribute('weight'))->toBe(500)
            ->and($item->getAttribute('dimensions'))->toBe(['length' => 10, 'width' => 10, 'height' => 5])
            ->and($item->getAttribute('requires_shipping'))->toBeTrue()
            ->and($item->getAttribute('is_taxable'))->toBeTrue()
            ->and($item->getAttribute('tax_class'))->toBe('standard')
            ->and($item->getAttribute('currency'))->toBe('USD')
            ->and($item->getAttribute('bundle_source'))->toBe('ticket_type:t1');
    });

    it('strips composition attributes from raw cart lines', function (): void {
        $injected = [
            'components' => [[
                'product_id' => 'expensive-item',
                'quantity' => 99,
                'tracks_inventory' => true,
            ]],
            'components_fingerprint' => 'forged-fingerprint',
            'legitimate' => 'kept',
        ];

        $item = $this->cart->add('raw-1', 'Raw line', 100, 1, $injected);

        expect($item->getAttribute('components'))->toBeNull()
            ->and($item->getAttribute('components_fingerprint'))->toBeNull()
            ->and($item->getAttribute('legitimate'))->toBe('kept');

        $this->cart->update('raw-1', ['attributes' => $injected]);

        expect($this->cart->get('raw-1')?->getAttribute('components'))->toBeNull();

        $this->cart->add([['id' => 'bulk-1', 'name' => 'Bulk line', 'price' => 100, 'attributes' => $injected]]);
        $buyable = $this->cart->addBuyable(createTestBuyable(), extraAttributes: $injected);

        expect($this->cart->get('bulk-1')?->getAttribute('components'))->toBeNull()
            ->and($this->cart->get('bulk-1')?->getAttribute('legitimate'))->toBe('kept')
            ->and($buyable->getAttribute('components'))->toBeNull();
    });
});
