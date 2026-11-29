<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Services\PaymentAttemptManager;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class DemoPaymentController extends Controller
{
    public function show(CheckoutSession $checkoutSession): View
    {
        $this->ensureCheckoutSessionAccessible($checkoutSession);
        abort_unless(app(PaymentAttemptManager::class)->currentAttemptGateway($checkoutSession) === 'demo', 404);

        return view('payments.demo-gateway', [
            'checkoutSession' => $checkoutSession,
            'requestedPaymentMethod' => $checkoutSession->payment_data['requested_payment_method'] ?? 'card',
        ]);
    }

    public function process(CheckoutSession $checkoutSession, string $decision): RedirectResponse
    {
        $this->ensureCheckoutSessionAccessible($checkoutSession);

        abort_unless(in_array($decision, ['success', 'failure', 'cancel'], true), 404);

        return DB::transaction(function () use ($checkoutSession, $decision): RedirectResponse {
            $session = CheckoutSession::query()->whereKey($checkoutSession->getKey())->lockForUpdate()->firstOrFail();
            $this->ensureCheckoutSessionAccessible($session);

            $attempts = app(PaymentAttemptManager::class);
            abort_unless($attempts->currentAttemptGateway($session) === 'demo' && $session->status instanceof AwaitingPayment, 404);

            $paymentData = $session->payment_data ?? [];
            $callbackToken = $paymentData['callback_token'] ?? null;
            abort_unless(is_string($callbackToken) && $callbackToken !== '', 404);

            $status = match ($decision) {
                'success' => 'completed',
                'failure' => 'failed',
                default => 'cancelled',
            };
            $existing = $paymentData['demo_gateway'] ?? [];
            if (($existing['payment_id'] ?? null) === $session->payment_id) {
                abort_unless(($existing['status'] ?? null) === $status, 409);
            } else {
                $paymentData['demo_gateway'] = [
                    'status' => $status,
                    'payment_id' => $session->payment_id,
                    'transaction_id' => $decision === 'success' ? 'demo-txn-' . Str::upper(Str::random(12)) : null,
                    'amount' => $session->grand_total,
                    'currency' => $session->currency,
                    'requested_payment_method' => $paymentData['requested_payment_method'] ?? null,
                    'processed_at' => now()->toIso8601String(),
                    'message' => match ($decision) {
                        'success' => 'Demo payment completed successfully.',
                        'failure' => 'Demo payment failed.',
                        default => 'Demo payment was cancelled.',
                    },
                ];
                CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);
            }

            return redirect()->route("checkout.payment.demo.{$decision}", [
                (string) config('checkout.defaults.session_query_param', 'session') => $session->id,
                'checkout_callback_token' => $callbackToken,
            ]);
        });
    }

    private function ensureCheckoutSessionAccessible(CheckoutSession $checkoutSession): void
    {
        $owner = OwnerContext::resolve();

        if ($owner === null) {
            abort(404);
        }

        if ($checkoutSession->owner_type === null || $checkoutSession->owner_id === null) {
            abort(404);
        }

        if (
            $checkoutSession->owner_type !== $owner->getMorphClass()
            || (string) $checkoutSession->owner_id !== (string) $owner->getKey()
        ) {
            abort(404);
        }
    }
}
