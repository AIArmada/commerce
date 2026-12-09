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
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final readonly class ManualRedeemVoucherAction
{
    public static function make(?string $name = null): Action
    {
        $action = Action::make($name ?? self::getDefaultName());

        $action->label('Manual Redeem');
        $action->icon(Heroicon::OutlinedReceiptPercent);
        $action->color('warning');
        $action->modalHeading('Manually Redeem Voucher');
        $action->modalDescription('Record a manual redemption for POS or offline usage.');

        $action->visible(fn (Voucher $record): bool => $record->allows_manual_redemption && $record->hasUsageLimitRemaining());

        $action->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.update'));

        $action->form(fn (Voucher $record): array => [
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

        $action->action(static function (Voucher $record, array $data, VoucherUsageRecorder $recorder): void {
            if (OwnerScopeConfigFactory::forModelClass(Voucher::class)->enabled) {
                /** @var Voucher $record */
                $record = OwnerWriteGuard::findOrFailForOwner(Voucher::class, $record->getKey());
            }

            if (! $record->allows_manual_redemption || ! $record->hasUsageLimitRemaining()) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'This voucher can no longer be redeemed manually.',
                ]);
            }

            $amount = $data['discount_amount'] ?? null;
            $discountCents = is_string($amount) || is_int($amount) || is_float($amount)
                ? MoneyHelper::displayToCents((string) $amount)
                : null;

            if ($discountCents === null || $discountCents < 1) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'Enter a discount amount of at least 0.01.',
                ]);
            }

            $discount = Money::{$record->currency}($discountCents);

            $user = Filament::auth()->user();
            abort_unless($user instanceof Model, 403);

            $reference = $data['reference'] ?? null;
            $notes = $data['notes'] ?? null;

            if ($reference !== null && (! is_string($reference) || mb_strlen($reference) > 100)) {
                throw ValidationException::withMessages(['reference' => 'Enter a reference of at most 100 characters.']);
            }

            if ($notes !== null && ! is_string($notes)) {
                throw ValidationException::withMessages(['notes' => 'Enter valid redemption notes.']);
            }

            $recorder->handle(
                code: $record->code,
                discountAmount: $discount,
                channel: (string) config('vouchers.redemption.manual_channel', 'manual'),
                metadata: ['manual_by' => $user->getKey(), 'reference' => $reference],
                redeemedBy: EloquentRecordReference::fromModel($user),
                notes: $notes,
                voucherId: $record->id,
            );

            Notification::make()
                ->title('Voucher redeemed')
                ->body('Manual redemption recorded successfully.')
                ->success()
                ->send();
        });

        return $action;
    }

    public static function getDefaultName(): string
    {
        return 'manual_redeem';
    }
}
