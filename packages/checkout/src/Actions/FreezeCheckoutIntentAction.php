<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Data\CheckoutIntentData;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\States\Pending;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use InvalidArgumentException;
use RuntimeException;

final readonly class FreezeCheckoutIntentAction
{
    public function handle(CheckoutSession $session, CheckoutIntentData $data): void
    {
        $connection = $session->getConnection();

        $connection->transaction(function () use ($session, $data): void {
            if (CheckoutSession::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(CheckoutSession::class, $session->getKey(), lockForUpdate: true);
            }

            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked instanceof CheckoutSession || ! $locked->status->is(Pending::class) || $locked->currency !== $data->currency) {
                throw new InvalidArgumentException('Only a pending checkout with matching currency may freeze intent.');
            }

            $metadata = $locked->payment_data ?? [];
            $context = ['checkout_actor' => ['type' => $data->actorType, 'id' => $data->actorId], ...$data->context];

            $alreadyFrozen = array_key_exists('checkout_actor', $metadata);

            if ($alreadyFrozen && (! $this->sameValue($locked->billing_data ?? [], $data->billing) || $locked->selected_payment_gateway !== $data->paymentGateway)) {
                throw new RuntimeException('Checkout billing or gateway is already frozen with different values.');
            }

            foreach ($context as $key => $value) {
                if (($alreadyFrozen && ! array_key_exists($key, $metadata)) || (array_key_exists($key, $metadata) && ! $this->sameValue($metadata[$key], $value))) {
                    throw new RuntimeException('Checkout intent metadata is already frozen with different values.');
                }

                $metadata[$key] = $value;
            }

            if ($alreadyFrozen) {
                CheckoutSessionStore::syncFromLocked($session, $locked);

                return;
            }

            CheckoutSessionStore::persist($locked, [
                'billing_data' => $data->billing,
                'selected_payment_gateway' => $data->paymentGateway,
                'payment_data' => $metadata,
            ]);

            CheckoutSessionStore::syncFromLocked($session, $locked);
        });
    }

    private function sameValue(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if (! is_array($left) || ! is_array($right) || count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $key => $value) {
            if (! array_key_exists($key, $right) || ! $this->sameValue($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }
}
