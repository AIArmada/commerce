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
        return DB::transaction(function () use ($sessionId, $callbackType, $payload, $expectedGateways, $callbackToken): CheckoutCallbackResult {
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

            return OwnerContext::withOwner($owner, function () use ($session, $callbackType, $payload): CheckoutCallbackResult {
                $result = $this->checkoutService->handlePaymentCallback($session, $callbackType, $payload);
                $processedSession = $session->fresh() ?? $session;

                if ($callbackType === 'success' && $result->success) {
                    $paymentData = $processedSession->payment_data ?? [];
                    $paymentData['callback_token_consumed_at'] = CarbonImmutable::now()->toIso8601String();
                    CheckoutSessionStore::persist($processedSession, ['payment_data' => $paymentData]);
                    $processedSession->refresh();
                }

                return CheckoutCallbackResult::processed($processedSession, $result);
            });
        }, 3);
    }

    private function attemptManager(): PaymentAttemptManager
    {
        return $this->attemptManager ?? app(PaymentAttemptManager::class);
    }
}
