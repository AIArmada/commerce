<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use AIArmada\FilamentDocs\Queries\DocumentPaymentTotals;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use AIArmada\FilamentDocs\Support\PaymentAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Action to record a payment against a document.
 */
final class RecordPaymentAction
{
    public static function make(): Action
    {
        return Action::make('record_payment')
            ->authorize(fn (?Doc $record): bool => $record !== null ? FilamentGate::allows('update', $record) : FilamentGate::allows('updateAny', Doc::class))
            ->label('Record Payment')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->visible(fn (Doc $record): bool => self::canRecordPayment($record))
            ->form(fn (Doc $record): array => self::getFormSchema($record))
            ->action(fn (Doc $record, array $data) => self::recordPayment($record, $data));
    }

    private static function canRecordPayment(Doc $record): bool
    {
        return in_array($record->status::class, [
            Sent::class,
            Pending::class,
            Overdue::class,
            PartiallyPaid::class,
        ], true);
    }

    /**
     * @return array<int, Component>
     */
    private static function getFormSchema(Doc $record): array
    {
        $remainingMinor = max(0, $record->total_minor - DocumentPaymentTotals::paidMinor($record));

        return [
            TextInput::make('amount_minor')
                ->label('Payment Amount (minor units)')
                ->required()
                ->integer()
                ->minValue(1)
                ->step(1)
                ->default($remainingMinor)
                ->maxValue($remainingMinor)
                ->helperText('Outstanding: ' . MoneyFormatter::formatMinor($remainingMinor, $record->currency)),

            Select::make('payment_method')
                ->label('Payment Method')
                ->required()
                ->options(config('docs.payment_methods', [
                    'bank_transfer' => 'Bank Transfer',
                    'cash' => 'Cash',
                    'credit_card' => 'Credit Card',
                ]))
                ->default(array_key_first(config('docs.payment_methods', ['bank_transfer' => 'Bank Transfer']))),

            TextInput::make('reference')
                ->label('Reference / Transaction ID')
                ->placeholder('Bank reference, cheque number, etc.'),

            DateTimePicker::make('paid_at')
                ->label('Payment Date')
                ->required()
                ->default(CarbonImmutable::now())
                ->maxDate(CarbonImmutable::now()),

            Textarea::make('notes')
                ->label('Notes')
                ->rows(2)
                ->placeholder('Additional notes about this payment'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function recordPayment(Doc $record, array $data): void
    {
        DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');

        $amountMinor = PaymentAmount::parse($data['amount_minor'] ?? null);

        try {
            app(DocumentPaymentRecorder::class)->record((string) $record->getKey(), [
                'amount_minor' => $amountMinor,
                'currency' => $record->currency,
                'payment_method' => $data['payment_method'],
                'reference' => $data['reference'] ?? null,
                'paid_at' => $data['paid_at'],
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (InvalidArgumentException | ModelNotFoundException $exception) {
            throw ValidationException::withMessages([
                'amount_minor' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Filament docs record payment action failed.', [
                'doc_id' => $record->getKey(),
                'amount_minor' => $amountMinor,
                'error' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title(__('Payment Failed'))
                ->body(__('The payment could not be recorded. Please try again.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Payment Recorded')
            ->body(MoneyFormatter::formatMinor($amountMinor, $record->currency) . ' payment recorded successfully.')
            ->success()
            ->send();
    }
}
