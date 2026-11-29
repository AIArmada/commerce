<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Checkout\Data\CheckoutResult;
use AIArmada\Checkout\Events\CheckoutCompleted;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Support\CheckoutResultFactory;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CheckoutFinalizer
{
    public function __construct(
        private readonly Dispatcher $events,
        private readonly ?CartManagerInterface $cartManager = null,
    ) {}

    public function finalize(CheckoutSession $session, bool $consumeCallbackToken = false): CheckoutResult
    {
        if ($session->status->is(Completed::class)) {
            return CheckoutResultFactory::success($session);
        }

        if (! $session->status->is(Processing::class)) {
            CheckoutSessionStore::transitionStatus($session, Processing::class);
        }

        $attributes = [];

        if ($consumeCallbackToken) {
            $paymentData = $session->payment_data ?? [];
            $paymentData['callback_token_consumed_at'] = CarbonImmutable::now()->toIso8601String();
            $attributes['payment_data'] = $paymentData;
        }

        CheckoutSessionStore::persistAndTransition($session, $attributes, Completed::class);

        $this->events->dispatch(new CheckoutCompleted($session));

        $cartId = $session->getAttribute('cart_id');
        $version = $session->cart_snapshot['version'] ?? null;

        // Never clear a cart that changed after the purchased revision was captured.
        if (is_string($cartId) && $cartId !== '' && is_int($version) && $version > 0) {
            $revision = CartRevision::of($cartId, $version);
            $ownerType = $session->owner_type;
            $ownerId = $session->owner_id;
            $session->getConnection()->afterCommit(function () use ($cartId, $revision, $ownerType, $ownerId): void {
                try {
                    $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
                    OwnerContext::withOwner($owner, fn () => $this->clearCart($cartId, $revision));
                } catch (Throwable $exception) {
                    Log::warning('Completed checkout cart cleanup failed', [
                        'cart_id' => $cartId,
                        'exception' => $exception::class,
                    ]);
                }
            });
        }

        return CheckoutResultFactory::success($session);
    }

    private function clearCart(string $cartId, CartRevision $revision): void
    {
        $cartManager = $this->cartManager;

        if ($cartManager === null) {
            if (! app()->bound(CartManagerInterface::class)) {
                return;
            }

            $resolved = app(CartManagerInterface::class);

            if (! $resolved instanceof CartManagerInterface) {
                return;
            }

            $cartManager = $resolved;
        }

        $cartManager->getById($cartId)?->clearIfUnchanged($revision);
    }
}
