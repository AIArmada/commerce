<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\CustomerPortal\Pages;

use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\FilamentCashierChip\Concerns\HasSetupPaymentMethodIdempotencyKey;
use AIArmada\FilamentCashierChip\Concerns\InteractsWithBillable;
use BackedEnum;
use Exception;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use UnitEnum;

class PaymentMethods extends Page
{
    use HasSetupPaymentMethodIdempotencyKey;
    use InteractsWithBillable;

    #[Locked]
    public ?string $addPaymentMethodUrl = null;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCreditCard;

    /** @var view-string */
    protected string $view = 'filament-cashier-chip::pages.payment-methods';

    protected static ?string $slug = 'billing/payment-methods';

    public static function getNavigationLabel(): string
    {
        return __('filament-cashier-chip::filament-cashier-chip.payment_methods.title');
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cashier-chip.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-cashier-chip.billing.navigation_sort.payment_methods');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-cashier-chip.billing.features.payment_methods', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        return [
            'billable' => $this->getBillable(),
            'paymentMethods' => $this->getPaymentMethods(),
            'defaultPaymentMethod' => $this->getDefaultPaymentMethod(),
        ];
    }

    public function getAddPaymentMethodUrl(): string
    {
        if ($this->addPaymentMethodUrl !== null) {
            return AbsoluteHttpUrl::normalize($this->addPaymentMethodUrl) ?? '#';
        }

        $billable = $this->getBillable();

        if (! $billable || ! method_exists($billable, 'setupPaymentMethodUrl')) {
            return '#';
        }

        $successUrl = config('filament-cashier-chip.billing.redirects.after_payment_method_added')
            ?? $this->billingRoute('pages.billing.payment-methods');

        try {
            $url = $billable->setupPaymentMethodUrl($this->setupPaymentMethodOptions([
                'success_url' => $successUrl,
                'cancel_url' => $this->billingRoute('pages.billing.payment-methods'),
            ]));

            $url = AbsoluteHttpUrl::normalize($url);

            if ($url === null) {
                return '#';
            }

            return $this->addPaymentMethodUrl = $url;
        } catch (Exception $exception) {
            report($exception);

            Notification::make()
                ->title(__('Unable to start adding a payment method'))
                ->body(__('Something went wrong. Please try again later.'))
                ->danger()
                ->send();

            return '#';
        }
    }

    public function redirectToAddPaymentMethod(): mixed
    {
        $url = $this->getAddPaymentMethodUrl();

        if ($url === '' || $url === '#') {
            return null;
        }

        return redirect()->away($url);
    }

    public function setAsDefault(string $paymentMethodId): void
    {
        $billable = $this->getBillable();

        if (! $billable) {
            Notification::make()
                ->title(__('Unable to update payment method'))
                ->danger()
                ->send();

            return;
        }

        if (! method_exists($billable, 'updateDefaultPaymentMethod')) {
            Notification::make()
                ->title(__('Unable to update payment method'))
                ->danger()
                ->send();

            return;
        }

        try {
            $billable->updateDefaultPaymentMethod($paymentMethodId);

            Notification::make()
                ->title(__('Default payment method updated'))
                ->success()
                ->send();
        } catch (Exception $e) {
            report($e);

            Notification::make()
                ->title(__('Failed to update default payment method'))
                ->body(__('Something went wrong. Please try again later.'))
                ->danger()
                ->send();
        }
    }

    public function deletePaymentMethod(string $paymentMethodId): void
    {
        $billable = $this->getBillable();

        if (! $billable) {
            Notification::make()
                ->title(__('Unable to delete payment method'))
                ->danger()
                ->send();

            return;
        }

        if (! method_exists($billable, 'deletePaymentMethod')) {
            Notification::make()
                ->title(__('Unable to delete payment method'))
                ->danger()
                ->send();

            return;
        }

        try {
            $billable->deletePaymentMethod($paymentMethodId);

            Notification::make()
                ->title(__('Payment method deleted'))
                ->success()
                ->send();
        } catch (Exception $e) {
            report($e);

            Notification::make()
                ->title(__('Failed to delete payment method'))
                ->body(__('Something went wrong. Please try again later.'))
                ->danger()
                ->send();
        }
    }

    public function formatCardBrand(string $brand): string
    {
        $brands = [
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            'amex' => 'American Express',
            'discover' => 'Discover',
            'jcb' => 'JCB',
            'diners' => 'Diners Club',
            'unionpay' => 'UnionPay',
        ];

        return $brands[mb_strtolower($brand)] ?? ucfirst($brand);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_payment_method')
                ->label(__('Add Payment Method'))
                ->icon(Heroicon::OutlinedPlus)
                ->color('primary')
                ->action(fn () => $this->redirectToAddPaymentMethod()),
        ];
    }
}
