<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\Services\PaymentAttemptManager;
use AIArmada\Checkout\Support\CheckoutCallbackResult;
use AIArmada\Checkout\Support\CheckoutCallbackStatePolicy;
use AIArmada\Checkout\Support\CheckoutCallbackTokenPolicy;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class HandleCheckoutPaymentCallback
{
    public function __construct(
        private CheckoutServiceInterface $checkoutService,
        private CheckoutCallbackStatePolicy $statePolicy,
        private ?PaymentAttemptManager $attemptManager = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>|null  $expectedGateways
     */
    public function handle(
        string $sessionId,
        string $callbackType,
        array $payload = [],
        ?array $expectedGateways = null,
        ?string $callbackToken = null,
    ): CheckoutCallbackResult {
        if (! Str::isUuid($sessionId)) {
            return CheckoutCallbackResult::notFound();
        }

        $authorized = (new CheckoutSession)->getConnection()->transaction(function () use ($sessionId, $callbackType, $payload, $expectedGateways, $callbackToken): CheckoutCallbackResult | CheckoutSession {
            $session = CheckoutSession::withoutOwnerScope()
                ->whereKey($sessionId)
                ->lockForUpdate()
                ->first();

            if ($session === null || ! in_array($callbackType, ['success', 'failure', 'cancel'], true)) {
                return CheckoutCallbackResult::notFound();
            }

            if ($callbackToken !== null && ! app(CheckoutCallbackTokenPolicy::class)->isValid($session, $callbackToken)) {
                return CheckoutCallbackResult::notFound();
            }

            if ($expectedGateways !== null) {
                $gateway = $this->attemptManager()->currentAttemptGateway($session);

                if ($gateway === null || ! in_array($gateway, $expectedGateways, true)) {
                    return CheckoutCallbackResult::notFound();
                }
            }

            if (($session->owner_type === null) !== ($session->owner_id === null)) {
                return CheckoutCallbackResult::notFound();
            }

            $owner = $session->hasOwner() ? $session->owner : null;

            if ($session->hasOwner() && ! $owner instanceof Model) {
                return CheckoutCallbackResult::notFound();
            }

            if ($this->statePolicy->isCallbackIdempotent($session)) {
                return CheckoutCallbackResult::alreadyCompleted($session);
            }

            if (! $this->statePolicy->canHandleCallback($session, $callbackType)) {
                return CheckoutCallbackResult::notFound();
            }

            if ($callbackType === 'success' && $payload === [] && $session->payment_id !== null) {
                return $session;
            }

            return OwnerContext::withOwner($owner, fn (): CheckoutCallbackResult => $this->processAuthorizedCallback($session, $callbackType, $payload));
        }, 3);

        if ($authorized instanceof CheckoutCallbackResult) {
            return $authorized;
        }

        return OwnerContext::withOwner(
            $authorized->hasOwner() ? $authorized->owner : null,
            fn (): CheckoutCallbackResult => $this->processAuthorizedCallback($authorized, $callbackType, $payload),
        );
    }

    /** @param array<string, mixed> $payload */
    private function processAuthorizedCallback(CheckoutSession $session, string $callbackType, array $payload): CheckoutCallbackResult
    {
        $result = $this->checkoutService->handlePaymentCallback($session, $callbackType, $payload);

        return CheckoutCallbackResult::processed($session, $result);
    }

    private function attemptManager(): PaymentAttemptManager
    {
        return $this->attemptManager ?? app(PaymentAttemptManager::class);
    }
}
