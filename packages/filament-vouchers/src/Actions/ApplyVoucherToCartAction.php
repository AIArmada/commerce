<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Actions;

use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\Vouchers\Exceptions\VoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherApplicator;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class ApplyVoucherToCartAction
{
    public static function make(): Action
    {
        return Action::make('apply_voucher')
            ->label('Apply Voucher')
            ->icon(Heroicon::OutlinedTicket)
            ->color('success')
            ->modalHeading('Apply Voucher to Cart')
            ->modalDescription('Enter a voucher code to apply a discount to this cart.')
            ->modalSubmitActionLabel('Apply Voucher')
            ->authorize(static fn (): bool => FilamentPermission::hasAbility('voucher.update'))
            ->form([
                TextInput::make('voucher_code')
                    ->label('Voucher Code')
                    ->placeholder('e.g., SUMMER2024')
                    ->required()
                    ->maxLength(255)
                    ->autocomplete(false)
                    ->live(onBlur: true)
                    ->helperText('Enter the voucher code you want to apply to this cart.'),
            ])
            ->action(function (array $data, Model $record, CartInstanceManager $cartInstances, CartVoucherApplicator $applicator): void {
                $code = $data['voucher_code'] ?? '';

                if (! CartSnapshotAccess::allows($record)) {
                    Notification::make()
                        ->warning()
                        ->title('Not Authorized')
                        ->body('You cannot modify this cart.')
                        ->icon(Heroicon::OutlinedExclamationCircle)
                        ->send();

                    return;
                }

                $identifierValue = $record->getAttribute('identifier');
                $identifier = is_string($identifierValue) ? $identifierValue : '';

                try {
                    $cartInstance = $cartInstances->resolveForSnapshot(CartSnapshotAccess::snapshotData($record));

                    $applicator->handle($cartInstance, $code);

                    Notification::make()
                        ->success()
                        ->title('Voucher Applied Successfully')
                        ->body("The voucher '{$code}' has been applied to the cart.")
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->send();

                } catch (VoucherException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Voucher Application Failed')
                        ->body($exception->getMessage())
                        ->icon(Heroicon::OutlinedXCircle)
                        ->persistent()
                        ->send();

                    Log::warning('Failed to apply voucher to cart', [
                        'code' => $code,
                        'cart_identifier' => $identifier,
                        'error' => $exception->getMessage(),
                    ]);
                } catch (Throwable $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Unexpected Error')
                        ->body('An unexpected error occurred while applying the voucher.')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->persistent()
                        ->send();

                    Log::error('Unexpected error applying voucher to cart', [
                        'code' => $code,
                        'cart_identifier' => $identifier,
                        'error' => $exception->getMessage(),
                        'trace' => $exception->getTraceAsString(),
                    ]);
                }
            });
    }
}
