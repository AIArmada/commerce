<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

trait InteractsWithBillable
{
    protected function getBillable(): ?Model
    {
        $user = filament()->auth()->user();

        if (! $user instanceof Model) {
            return null;
        }

        $billableModel = config('filament-cashier-chip.billing.billable_model');

        if ($billableModel && $user instanceof $billableModel) {
            return $user;
        }

        if (method_exists($user, 'currentTeam')) {
            $team = $user->getAttribute('currentTeam');

            return $team instanceof Model ? $team : $user;
        }

        return $user;
    }

    /**
     * Get payment methods for the billable.
     *
     * @return Collection<int, mixed>
     */
    protected function getPaymentMethods(): Collection
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'paymentMethods')) {
            return collect();
        }

        return $billable->paymentMethods();
    }

    protected function getDefaultPaymentMethod(): mixed
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'defaultPaymentMethod')) {
            return null;
        }

        return $billable->defaultPaymentMethod();
    }

    protected function billableHasMethod(string $method): bool
    {
        $billable = $this->getBillable();

        return $billable !== null && method_exists($billable, $method);
    }

    protected function getBillingPanelId(): string
    {
        $panel = filament()->getCurrentPanel();

        if ($panel !== null) {
            return $panel->getId();
        }

        return (string) config('filament-cashier-chip.billing.panel_id', 'billing');
    }

    /**
     * Get a route for the billing panel.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function billingRoute(string $name, array $parameters = []): string
    {
        $panelId = $this->getBillingPanelId();

        return route("filament.{$panelId}.{$name}", $parameters);
    }
}
