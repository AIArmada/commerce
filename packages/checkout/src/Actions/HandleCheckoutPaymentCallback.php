<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\Services\PaymentAttemptManager;
use AIArmada\Checkout\Support\CheckoutCallbackResult;
use AIArmada\Checkout\Support\CheckoutCallbackStatePolicy;
use AIArmada\Checkout\Support\CheckoutCallbackTokenPolicy;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
        $authorized = DB::transaction(function () use ($sessionId, $callbackType, $payload, $expectedGateways, $callbackToken): CheckoutCallbackResult | CheckoutSession {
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

            // Revalidate the route/notification gateway against the locked
            // current attempt. An outer unlocked read cannot authorize a
            // callback for a generation that changed after that read.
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

            // A browser return must query the provider outside this lock.
            // The service checks the captured attempt identity again before
            // accepting the result under a new lock.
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
            fn (): CheckoutCallbackResult => $this->processAuthorizedCallback($authorized, $callbackType, $payload, lockConsumption: true),
        );
    }

    /** @param array<string, mixed> $payload */
    private function processAuthorizedCallback(CheckoutSession $session, string $callbackType, array $payload, bool $lockConsumption = false): CheckoutCallbackResult
    {
        $result = $this->checkoutService->handlePaymentCallback($session, $callbackType, $payload);

        if ($callbackType === 'success' && $result->success) {
            $consume = static function (CheckoutSession $processed): void {
                $paymentData = $processed->payment_data ?? [];
                $paymentData['callback_token_consumed_at'] = CarbonImmutable::now()->toIso8601String();
                CheckoutSessionStore::persist($processed, ['payment_data' => $paymentData]);
            };

            if ($lockConsumption) {
                DB::transaction(function () use ($session, $consume): void {
                    $locked = CheckoutSession::whereKey($session->getKey())->lockForUpdate()->first();

                    if ($locked !== null && $this->statePolicy->isCallbackIdempotent($locked)) {
                        $consume($locked);
                        $session->setRawAttributes($locked->getAttributes(), true);
                    }
                });
            } else {
                $consume($session);
            }
        }

        return CheckoutCallbackResult::processed($session, $result);
    }

    private function attemptManager(): PaymentAttemptManager
    {
        return $this->attemptManager ?? app(PaymentAttemptManager::class);
    }
}
