<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Actions;

use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherUsageRecorder;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Akaunting\Money\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class ManualRedeemVoucherAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Manual Redeem');
        $this->icon(Heroicon::OutlinedReceiptPercent);
        $this->color('warning');
        $this->modalHeading('Manually Redeem Voucher');
        $this->modalDescription('Record a manual redemption for POS or offline usage.');

        $this->visible(fn (Voucher $record): bool => $record->allows_manual_redemption && $record->hasUsageLimitRemaining());

        $this->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.update'));

        $this->form(fn (Voucher $record): array => [
            TextInput::make('discount_amount')
                ->label('Discount Amount')
                ->numeric()
                ->required()
                ->minValue(0.01)
                ->suffix($record->currency)
                ->helperText('The discount amount applied'),

            TextInput::make('reference')
                ->label('Reference')
                ->maxLength(100)
                ->helperText('Order ID, receipt number, etc.'),

            Textarea::make('notes')
                ->label('Notes')
                ->rows(2)
                ->helperText('Additional notes about this redemption'),
        ]);

        $this->action(function (Voucher $record, array $data): void {
            if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
                /** @var Voucher $record */
                $record = OwnerWriteGuard::findOrFailForOwner(Voucher::class, $record->getKey());
            }

            // Revalidate the visibility preconditions server-side: the form
            // state may be stale or forged by the time the action runs.
            if (! $record->allows_manual_redemption || ! $record->hasUsageLimitRemaining()) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'This voucher can no longer be redeemed manually.',
                ]);
            }

            $discountCents = MoneyHelper::displayToCents((string) ($data['discount_amount'] ?? ''));

            if ($discountCents === null || $discountCents < 1) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'Enter a discount amount of at least 0.01.',
                ]);
            }

            $discount = Money::{$record->currency}($discountCents);

            $user = Auth::user();

            app(VoucherUsageRecorder::class)->handle(
                code: $record->code,
                discountAmount: $discount,
                channel: (string) config('vouchers.redemption.manual_channel', 'manual'),
                metadata: ['manual_by' => $user?->id, 'reference' => $data['reference'] ?? null],
                redeemedBy: EloquentRecordReference::fromModel($user),
                notes: $data['notes'] ?? null,
                voucherId: $record->id,
            );

            Notification::make()
                ->title('Voucher redeemed')
                ->body('Manual redemption recorded successfully.')
                ->success()
                ->send();
        });
    }

    public static function getDefaultName(): string
    {
        return 'manual_redeem';
    }
}
