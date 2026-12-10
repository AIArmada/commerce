<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Integrations;

use AIArmada\Cart\Cart as LiveCart;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\FilamentCart\Resources\CartResource;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\VoucherCartConditionQuery;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Exceptions\VoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherApplicator;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherConditions;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherRemoval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class FilamentCartBridge
{
    private bool $available;

    private bool $warmed = false;

    /** @var class-string<Model>|null */
    private ?string $cartModel = null;

    /** @var class-string|null */
    private ?string $cartResource = null;

    public function __construct()
    {
        $this->available = interface_exists(SnapshotsApi::class) && class_exists(CartResource::class);

        if ($this->available) {
            $this->cartResource = CartResource::class;
        }
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function isWarmed(): bool
    {
        return $this->warmed;
    }

    public function warm(): void
    {
        if ($this->warmed || ! $this->available) {
            return;
        }

        if (! class_exists(CartInstanceManager::class)) {
            Log::warning('FilamentCartBridge: CartInstanceManager not found, some features may be limited');
        }

        $this->warmed = true;
    }

    /**
     * @return class-string<Model>|null
     */
    public function getCartModel(): ?string
    {
        if (! $this->available) {
            return null;
        }

        if ($this->cartModel === null) {
            try {
                $this->cartModel = CartSnapshotAccess::snapshotModelClass();
            } catch (Throwable) {
                return null;
            }
        }

        return $this->cartModel;
    }

    /**
     * @return class-string|null
     */
    public function getCartResource(): ?string
    {
        return $this->cartResource;
    }

    public function resolveCartUrl(?string $identifier): ?string
    {
        if (! $this->available || $identifier === null || $identifier === '') {
            return null;
        }

        $model = $this->getCartModel();
        $resource = $this->getCartResource();

        if (! $model || ! $resource) {
            return null;
        }

        try {
            $query = $model::query();
            $query = CartSnapshotAccess::scope($query);

            /** @var Model|null $cart */
            $cart = $query
                ->where('identifier', $identifier)
                ->latest('created_at')
                ->first();

            if (! $cart instanceof Model) {
                return null;
            }

            return $resource::getUrl('view', ['record' => $cart]);
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to resolve cart URL', [
                'identifier' => $identifier,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function findCart(string $cartId): ?Model
    {
        if (! $this->available) {
            return null;
        }

        $model = $this->getCartModel();

        if (! $model) {
            return null;
        }

        try {
            $query = $model::query();

            return CartSnapshotAccess::scope($query)->find($cartId);
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to find cart', [
                'cart_id' => $cartId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function getCartInstance(Model $cart): ?LiveCart
    {
        if (! $this->available || ! class_exists(CartInstanceManager::class)) {
            return null;
        }

        if (! $this->isCartVisibleToCurrentOwner($cart)) {
            return null;
        }

        try {
            return app(CartInstanceManager::class)->resolveForSnapshot(CartSnapshotAccess::snapshotData($cart));
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to get cart instance', [
                'cart_id' => $cart->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return Collection<int, VoucherData>
     */
    public function getAppliedVouchers(Model $cart): Collection
    {
        $instance = $this->getCartInstance($cart);

        if (! $instance) {
            return collect();
        }

        try {
            $vouchers = [];

            foreach (app(CartVoucherConditions::class)->forCart($instance) as $condition) {
                if ($condition instanceof VoucherCondition) {
                    $vouchers[] = $condition->getVoucher();
                }
            }

            return collect($vouchers);
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to get applied vouchers', [
                'cart_id' => $cart->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return collect();
        }
    }

    /**
     * @throws VoucherException
     */
    public function applyVoucher(Model $cart, string $code): bool
    {
        if (! $this->isCartVisibleToCurrentOwner($cart)) {
            throw new VoucherException('You are not authorized to modify this cart');
        }

        $instance = $this->getCartInstance($cart);

        if (! $instance) {
            throw new VoucherException('Cart integration is not available');
        }

        app(CartVoucherApplicator::class)->handle($instance, $code);

        return true;
    }

    /**
     * @throws VoucherException
     */
    public function removeVoucher(Model $cart, string $code): bool
    {
        if (! $this->isCartVisibleToCurrentOwner($cart)) {
            throw new VoucherException('You are not authorized to modify this cart');
        }

        $instance = $this->getCartInstance($cart);

        if (! $instance) {
            throw new VoucherException('Cart integration is not available');
        }

        app(CartVoucherRemoval::class)->handle($instance, $code);

        return true;
    }

    public function hasVoucher(Model $cart, string $code): bool
    {
        if (! $this->isCartVisibleToCurrentOwner($cart)) {
            return false;
        }

        return $this->getAppliedVouchers($cart)
            ->contains(fn (VoucherData $voucher): bool => $voucher->code === $code);
    }

    public function countCartsWithVoucher(string $voucherCode): int
    {
        if (! $this->available) {
            return 0;
        }

        $model = $this->getCartModel();

        if (! $model) {
            return 0;
        }

        try {
            /** @var Builder<Model> $query */
            $query = $model::query();
            $query = CartSnapshotAccess::scope($query);

            return VoucherCartConditionQuery::apply($query, $voucherCode)->count();
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to count carts with voucher', [
                'voucher_code' => $voucherCode,
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * @return array{active_carts_with_vouchers: int, total_potential_discount: int}
     */
    public function getVoucherCartStats(): array
    {
        if (! $this->available) {
            return [
                'active_carts_with_vouchers' => 0,
                'total_potential_discount' => 0,
            ];
        }

        $model = $this->getCartModel();

        if (! $model) {
            return [
                'active_carts_with_vouchers' => 0,
                'total_potential_discount' => 0,
            ];
        }

        try {
            /** @var Builder<Model> $query */
            $query = $model::query();
            $query = CartSnapshotAccess::scope($query);
            $cartsWithVouchers = VoucherCartConditionQuery::apply($query, null)->count();

            return [
                'active_carts_with_vouchers' => $cartsWithVouchers,
                'total_potential_discount' => 0,
            ];
        } catch (Throwable $exception) {
            Log::debug('FilamentCartBridge: Failed to get voucher cart stats', [
                'error' => $exception->getMessage(),
            ]);

            return [
                'active_carts_with_vouchers' => 0,
                'total_potential_discount' => 0,
            ];
        }
    }

    private function isCartVisibleToCurrentOwner(Model $cart): bool
    {
        return CartSnapshotAccess::allows($cart);
    }
}
