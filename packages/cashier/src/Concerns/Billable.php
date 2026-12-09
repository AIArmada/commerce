<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Concerns;

use AIArmada\Cashier\Cashier;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Exceptions\Gateway\GatewayException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

trait Billable
{
    use ManagesGateway;

    /**
     * Get all subscriptions across all gateways.
     *
     * @return list<SubscriptionContract>
     */
    public function allSubscriptions(): array
    {
        $subscriptions = collect();

        foreach (Cashier::availableGateways() as $gateway) {
            try {
                $gatewaySubscriptions = $this->gateway($gateway)->subscriptions($this);
                $subscriptions = $subscriptions->merge($gatewaySubscriptions);
            } catch (GatewayException) {
            } catch (Throwable $e) {
                Log::warning('Cashier gateway subscription lookup failed.', [
                    'gateway' => $gateway,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        return array_values($subscriptions
            ->sortByDesc(fn ($sub) => $sub->createdAt())
            ->values()
            ->all());
    }

    public function findSubscription(string $type = 'default'): ?SubscriptionContract
    {
        foreach (Cashier::availableGateways() as $gateway) {
            try {
                $subscription = $this->gatewaySubscription($type, $gateway);
                if ($subscription) {
                    return $subscription;
                }
            } catch (GatewayException) {
            } catch (Throwable $e) {
                Log::warning('Cashier gateway subscription lookup failed.', [
                    'gateway' => $gateway,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        return null;
    }

    public function subscribedOnAny(string $type = 'default', ?string $price = null): bool
    {
        foreach (Cashier::availableGateways() as $gateway) {
            if ($this->subscribedViaGateway($type, $price, $gateway)) {
                return true;
            }
        }

        return false;
    }

    public function onTrialOnAny(string $type = 'default'): bool
    {
        foreach (Cashier::availableGateways() as $gateway) {
            try {
                $subscription = $this->gatewaySubscription($type, $gateway);
                if ($subscription && $subscription->onTrial()) {
                    return true;
                }
            } catch (GatewayException) {
            } catch (Throwable $e) {
                Log::warning('Cashier gateway subscription lookup failed.', [
                    'gateway' => $gateway,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        return false;
    }

    public function onGenericTrial(): bool
    {
        $trialEndsAt = $this->trial_ends_at;

        if (! $trialEndsAt) {
            return false;
        }

        if ($trialEndsAt instanceof CarbonInterface) {
            return $trialEndsAt->isFuture();
        }

        try {
            return CarbonImmutable::parse($trialEndsAt)->isFuture();
        } catch (Throwable) {
            return false;
        }
    }
}
