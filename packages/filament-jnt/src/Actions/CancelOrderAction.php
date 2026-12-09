<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Jnt\Enums\CancellationReason;
use AIArmada\Jnt\Features\Orders\Api\CancelStoredOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final readonly class CancelOrderAction
{
    public static function make(): Action
    {
        return Action::make('cancelOrder')
            ->label('Cancel Order')
            ->icon(Heroicon::XCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->authorize(fn (JntOrder $record): bool => self::authorized($record))
            ->modalHeading('Cancel J&T Order')
            ->modalDescription('This will cancel the order with J&T Express. This action cannot be undone.')
            ->modalSubmitActionLabel('Cancel Order')
            ->form([
                Select::make('reason')
                    ->label('Cancellation Reason')
                    ->options(self::getReasonOptions())
                    ->required()
                    ->searchable()
                    ->helperText('Select the reason for cancelling this order.'),
                Textarea::make('custom_reason')
                    ->label('Additional Details')
                    ->placeholder('Provide additional context if needed...')
                    ->rows(2)
                    ->maxLength(255)
                    ->visible(fn (callable $get): bool => $get('reason') === CancellationReason::OTHER->value),
            ])
            ->action(function (JntOrder $record, array $data): void {
                if (Filament::auth()?->user() === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to cancel orders.')
                        ->danger()
                        ->send();

                    return;
                }

                if (! self::authorized($record) || ! self::recordIsAccessible($record)) {
                    Notification::make()
                        ->title('Not Authorized')
                        ->body('You do not have access to this shipping order.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $validated = self::validateCancellationRequest($data);

                    if ($validated === null) {
                        return;
                    }

                    app(CancelStoredOrder::class)->execute((string) $record->getKey(), $validated['reason_string']);
                    $record->refresh();

                    Notification::make()
                        ->title('Order Cancelled')
                        ->body("Order {$record->order_id} has been cancelled successfully.")
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Cancellation Failed')
                        ->body('Unable to cancel this order. Please try again or check logs.')
                        ->danger()
                        ->send();
                }
            })
            ->visible(fn (JntOrder $record): bool => self::canCancel($record));
    }

    private static function authorized(JntOrder $record): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('update', $record);
    }

    private static function recordIsAccessible(JntOrder $record): bool
    {
        if (! $record->exists || ! Str::isUuid((string) $record->getKey())) {
            return false;
        }

        if (! OwnerScopeConfigFactory::forModelClass(JntOrder::class)->enabled) {
            return true;
        }

        try {
            OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $record->getKey());

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{reason: CancellationReason, reason_string: string}|null
     */
    private static function validateCancellationRequest(array $data): ?array
    {
        $reasonValue = $data['reason'] ?? null;
        $customReason = $data['custom_reason'] ?? null;
        $reasonValue = is_string($reasonValue) ? mb_trim($reasonValue) : '';
        $customReason = is_string($customReason) ? mb_trim($customReason) : '';

        if ($reasonValue === '') {
            Notification::make()
                ->title('Invalid Request')
                ->body('Please select a cancellation reason.')
                ->danger()
                ->send();

            return null;
        }

        $reason = CancellationReason::tryFrom($reasonValue);

        if ($reason === null) {
            Notification::make()
                ->title('Invalid Request')
                ->body('Please choose one of the supported cancellation reasons.')
                ->danger()
                ->send();

            return null;
        }

        if ($reason === CancellationReason::OTHER && $customReason === '') {
            Notification::make()
                ->title('Additional Details Required')
                ->body('Please provide additional details for the selected cancellation reason.')
                ->danger()
                ->send();

            return null;
        }

        if ($reason === CancellationReason::OTHER && mb_strlen($customReason) > 255) {
            Notification::make()
                ->title('Invalid Request')
                ->body('Additional details must be 255 characters or fewer.')
                ->danger()
                ->send();

            return null;
        }

        return [
            'reason' => $reason,
            'reason_string' => $reason === CancellationReason::OTHER
                ? $customReason
                : $reason->getDescription(),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function getReasonOptions(): array
    {
        $options = [];

        $options['Customer-Initiated'] = [];
        foreach (CancellationReason::customerInitiated() as $reason) {
            $options['Customer-Initiated'][$reason->value] = $reason->getDescription();
        }

        $options['Merchant-Initiated'] = [];
        foreach (CancellationReason::merchantInitiated() as $reason) {
            $options['Merchant-Initiated'][$reason->value] = $reason->getDescription();
        }

        $options['Delivery Issues'] = [];
        foreach (CancellationReason::deliveryIssues() as $reason) {
            $options['Delivery Issues'][$reason->value] = $reason->getDescription();
        }

        $options['Payment Issues'] = [];
        foreach (CancellationReason::paymentIssues() as $reason) {
            $options['Payment Issues'][$reason->value] = $reason->getDescription();
        }

        $options['Other'] = [
            CancellationReason::SYSTEM_ERROR->value => CancellationReason::SYSTEM_ERROR->getDescription(),
            CancellationReason::OTHER->value => CancellationReason::OTHER->getDescription(),
        ];

        return $options;
    }

    private static function canCancel(JntOrder $record): bool
    {
        return $record->isCancellable();
    }
}
