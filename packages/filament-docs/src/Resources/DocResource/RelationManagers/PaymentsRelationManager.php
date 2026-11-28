<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Contracts\DocumentPaymentEditor;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Features\Payments\Models\DocPayment;
use AIArmada\FilamentDocs\Support\DocPermissions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use AIArmada\FilamentDocs\Support\PaymentAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PaymentsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'payments';

    protected static ?string $recordTitleAttribute = 'reference';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                TextInput::make('amount_minor')
                    ->label('Amount (minor units)')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->step(1),

                Select::make('payment_method')
                    ->options(config('docs.payment_methods', [
                        'bank_transfer' => 'Bank Transfer',
                        'cash' => 'Cash',
                        'credit_card' => 'Credit Card',
                    ]))
                    ->required(),

                TextInput::make('reference')
                    ->maxLength(255),

                TextInput::make('transaction_id')
                    ->label('Transaction ID')
                    ->maxLength(255),

                DateTimePicker::make('paid_at')
                    ->label('Payment Date')
                    ->default(CarbonImmutable::now())
                    ->required(),

                Textarea::make('notes')
                    ->maxLength(500)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            ->columns([
                TextColumn::make('amount_minor')
                    ->formatStateUsing(fn (int | string $state, DocPayment $record): string => MoneyFormatter::formatMinor((int) $state, $record->currency))
                    ->sortable(),

                TextColumn::make('payment_method')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('reference')
                    ->searchable(),

                TextColumn::make('transaction_id')
                    ->label('Transaction ID')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('notes')
                    ->limit(30)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => DocPermissions::allows(DocPermissions::DOCUMENT, 'update'))
                    ->using(fn (array $data): DocPayment => static::recordPaymentForDoc($this->getOwnerDoc(), $data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (): bool => DocPermissions::allows(DocPermissions::DOCUMENT, 'update'))
                    ->using(fn (DocPayment $record, array $data): DocPayment => static::updatePaymentForDoc($this->getOwnerDoc(), $record, $data)),
            ])
            ->defaultSort('paid_at', 'desc');
    }

    /**
     * Record a payment through the domain recorder so row locks, currency
     * matching, remaining-balance caps, and status transitions all apply.
     *
     * Payments have no domain reversal: deletes are intentionally unavailable
     * and recorded amounts are immutable once persisted.
     *
     * @param  array<string, mixed>  $data
     */
    public static function recordPaymentForDoc(Doc $doc, array $data): DocPayment
    {
        DocsOwnerScope::assertCanMutateRecord($doc, 'Document not found.');

        $data['amount_minor'] = PaymentAmount::parse($data['amount_minor'] ?? null);

        try {
            $id = app(DocumentPaymentRecorder::class)->record((string) $doc->getKey(), array_merge($data, [
                'currency' => $doc->currency,
            ]));

            return $doc->payments()->findOrFail($id);
        } catch (InvalidArgumentException | ModelNotFoundException $exception) {
            throw ValidationException::withMessages([
                'amount_minor' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function updatePaymentForDoc(Doc $doc, DocPayment $payment, array $data): DocPayment
    {
        DocsOwnerScope::assertCanMutateRecord($doc, 'Document not found.');
        DocsOwnerScope::assertCanMutateRecord($payment, 'Payment not found.');

        if ((string) $payment->doc_id !== (string) $doc->getKey()) {
            throw ValidationException::withMessages([
                'doc_id' => __('Invalid payment record.'),
            ]);
        }

        if (array_key_exists('amount_minor', $data)) {
            $data['amount_minor'] = PaymentAmount::parse($data['amount_minor']);
        }

        app(DocumentPaymentEditor::class)->edit((string) $doc->getKey(), (string) $payment->getKey(), $data);

        return $payment->refresh();
    }

    private function getOwnerDoc(): Doc
    {
        $ownerRecord = $this->getOwnerRecord();

        if (! $ownerRecord instanceof Doc) {
            throw ValidationException::withMessages([
                'doc' => __('Invalid document context.'),
            ]);
        }

        return $ownerRecord;
    }
}
