<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Actions;

use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Vouchers\Exceptions\VoucherException;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Wallet\Api\WalletClaim;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final readonly class AddToMyWalletAction
{
    public static function make(): Action
    {
        return Action::make('add_to_my_wallet')
            ->label('Add to My Wallet')
            ->icon(Heroicon::OutlinedWallet)
            ->color('success')
            ->modalHeading('Add Voucher to My Wallet')
            ->modalDescription('Save this voucher to your wallet for later use.')
            ->modalSubmitActionLabel('Add to Wallet')
            ->visible(fn (): bool => Auth::check())
            ->form([
                Textarea::make('notes')
                    ->label('Notes (Optional)')
                    ->placeholder('Add a note about this voucher...')
                    ->maxLength(500)
                    ->rows(3)
                    ->helperText('You can add optional notes to remember why you saved this voucher.'),
            ])
            ->action(function (array $data, Voucher $record): void {
                $user = Auth::user();

                if (! $user instanceof Model) {
                    Notification::make()
                        ->warning()
                        ->title('Authentication Required')
                        ->body('You must be logged in to save vouchers to your wallet.')
                        ->icon(Heroicon::OutlinedExclamationCircle)
                        ->send();

                    return;
                }

                if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
                    $voucherQuery = Voucher::query();

                    $voucherQuery = OwnerQuery::applyToEloquentBuilder(
                        $voucherQuery,
                        OwnerContext::resolve(),
                        OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
                    );

                    $isVisible = $voucherQuery
                        ->whereKey($record->getKey())
                        ->exists();

                    if (! $isVisible) {
                        Notification::make()
                            ->warning()
                            ->title('Not Authorized')
                            ->body('You cannot save this voucher to your wallet.')
                            ->icon(Heroicon::OutlinedExclamationCircle)
                            ->send();

                        return;
                    }
                }

                try {
                    $metadata = ! empty($data['notes']) ? ['notes' => $data['notes']] : null;
                    $walletEntry = app(WalletClaim::class)->handle($record->code, EloquentRecordReference::fromModel($user) ?? throw new InvalidArgumentException('Wallet holder must be persisted.'), $metadata, (string) $record->getKey());

                    if (! $walletEntry->created) {
                        Notification::make()
                            ->info()
                            ->title('Already in Wallet')
                            ->body('This voucher is already saved in your wallet.')
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title('Added to Wallet')
                        ->body("The voucher '{$record->code}' has been added to your wallet.")
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->send();

                } catch (VoucherException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Failed to Add to Wallet')
                        ->body($exception->getMessage())
                        ->icon(Heroicon::OutlinedXCircle)
                        ->persistent()
                        ->send();

                    Log::warning('Failed to add voucher to wallet', [
                        'voucher_id' => $record->id,
                        'user_id' => $user->id ?? null,
                        'error' => $exception->getMessage(),
                    ]);
                } catch (Throwable $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Unexpected Error')
                        ->body('An unexpected error occurred while adding the voucher to your wallet.')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->persistent()
                        ->send();

                    Log::error('Unexpected error adding voucher to wallet', [
                        'voucher_id' => $record->id,
                        'user_id' => $user->id ?? null,
                        'error' => $exception->getMessage(),
                        'trace' => $exception->getTraceAsString(),
                    ]);
                }
            });
    }
}
