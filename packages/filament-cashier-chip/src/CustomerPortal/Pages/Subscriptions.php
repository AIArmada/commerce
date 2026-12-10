<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\CustomerPortal\Pages;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentCashierChip\Concerns\InteractsWithBillable;
use BackedEnum;
use Exception;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

class Subscriptions extends Page
{
    use InteractsWithBillable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowPath;

    /** @var view-string */
    protected string $view = 'filament-cashier-chip::pages.subscriptions';

    protected static ?string $slug = 'billing/subscriptions';

    public static function getNavigationLabel(): string
    {
        return __('filament-cashier-chip::filament-cashier-chip.subscriptions.title');
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cashier-chip.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-cashier-chip.billing.navigation_sort.subscriptions');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-cashier-chip.billing.features.subscriptions', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        return [
            'billable' => $this->getBillable(),
            'subscriptions' => $this->getSubscriptions(),
            'cancelledSubscriptions' => $this->getCancelledSubscriptions(),
        ];
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'subscriptions')) {
            Notification::make()
                ->title(__('Subscription not found'))
                ->danger()
                ->send();

            return;
        }

        try {
            $cancelled = app(SubscriptionsApi::class)->cancelBillableSubscription(
                new RecordReference($billable->getMorphClass(), (string) $billable->getKey()),
                $subscriptionId,
            );

            if (! $cancelled) {
                Notification::make()
                    ->title(__('Subscription not found'))
                    ->danger()
                    ->send();

                return;
            }

            Notification::make()
                ->title(__('Subscription cancelled'))
                ->body(__('Your subscription will remain active until the end of the billing period.'))
                ->success()
                ->send();
        } catch (Exception $e) {
            report($e);

            Notification::make()
                ->title(__('Failed to cancel subscription'))
                ->body(__('Something went wrong. Please try again later.'))
                ->danger()
                ->send();
        }
    }

    public function resumeSubscription(string $subscriptionId): void
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'subscriptions')) {
            Notification::make()
                ->title(__('Subscription not found'))
                ->danger()
                ->send();

            return;
        }

        try {
            $resumed = app(SubscriptionsApi::class)->resumeBillableSubscription(
                new RecordReference($billable->getMorphClass(), (string) $billable->getKey()),
                $subscriptionId,
            );

            if (! $resumed) {
                Notification::make()
                    ->title(__('Subscription not found'))
                    ->danger()
                    ->send();

                return;
            }

            Notification::make()
                ->title(__('Subscription resumed'))
                ->body(__('Your subscription has been reactivated.'))
                ->success()
                ->send();
        } catch (Exception $e) {
            report($e);

            Notification::make()
                ->title(__('Failed to resume subscription'))
                ->body(__('Something went wrong. Please try again later.'))
                ->danger()
                ->send();
        }
    }

    public function formatAmount(int $amount): string
    {
        $currency = config('cashier-chip.currency', 'MYR');

        return MoneyFormatter::formatMinor($amount, $currency);
    }

    /**
     * @return Collection<int, mixed>
     */
    protected function getSubscriptions(): Collection
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'subscriptions')) {
            return collect();
        }

        $activeStatuses = $this->getActiveStatuses();

        return $billable->subscriptions()
            ->whereIn('chip_status', $activeStatuses)
            ->with(['items', 'billable'])
            ->get();
    }

    /**
     * @return Collection<int, mixed>
     */
    protected function getCancelledSubscriptions(): Collection
    {
        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'subscriptions')) {
            return collect();
        }

        return $billable->subscriptions()
            ->onGracePeriod()
            ->with(['items', 'billable'])
            ->get();
    }

    /**
     * Get active subscription statuses.
     *
     * @return array<int, string>
     */
    protected function getActiveStatuses(): array
    {
        return [
            SubscriptionStatus::Active->value,
            SubscriptionStatus::Trialing->value,
            SubscriptionStatus::PastDue->value,
        ];
    }
}
