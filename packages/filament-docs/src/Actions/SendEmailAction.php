<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Actions;

use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\Docs\Models\Doc;
use AIArmada\FilamentDocs\Support\DocPermissions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class SendEmailAction
{
    public static function make(string $name = 'send_email'): Action
    {
        $make = static fn (): DeliveryApi => app(DeliveryApi::class);

        return Action::make($name)
            ->authorize(fn (): bool => DocPermissions::allows(DocPermissions::DOCUMENT, 'update'))
            ->label(__('Send Email'))
            ->icon('heroicon-o-envelope')
            ->color('info')
            ->modalHeading(__('Send Document via Email'))
            ->modalDescription(__('Send this document to the specified recipient.'))
            ->form([
                TextInput::make('to')
                    ->label(__('Recipient Email'))
                    ->email()
                    ->required()
                    ->default(fn (Doc $record): ?string => self::getRecipientEmail($record)),

                TextInput::make('cc')
                    ->label(__('CC'))
                    ->email()
                    ->nullable(),

                Select::make('template_id')
                    ->label(__('Email Template'))
                    ->options(function (?Doc $record = null) use ($make): array {
                        return $make()->sendTemplateOptions($record?->doc_type);
                    })
                    ->nullable()
                    ->searchable(),

                TextInput::make('subject')
                    ->label(__('Subject'))
                    ->required()
                    ->default(fn (Doc $record): string => __('Document: :number', ['number' => $record->doc_number])),

                Textarea::make('message')
                    ->label(__('Message'))
                    ->rows(5)
                    ->default(__('Please find the attached document.')),
            ])
            ->action(function (Doc $record, array $data) use ($make): void {
                self::sendEmail($record, $data, $make());
            })
            ->visible(fn (Doc $record): bool => self::getRecipientEmail($record) !== null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function sendEmail(Doc $record, array $data, ?DeliveryApi $deliveryApi = null): void
    {
        DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');

        try {
            ($deliveryApi ?? app(DeliveryApi::class))->sendDocumentEmail(
                docId: (string) $record->getKey(),
                recipientEmail: $data['to'],
                recipientName: self::getRecipientName($record),
                templateId: isset($data['template_id']) ? (string) $data['template_id'] : null,
                subject: $data['subject'] ?? null,
                body: $data['message'] ?? null,
                metadata: array_filter([
                    'cc' => $data['cc'] ?? null,
                ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            );

            Notification::make()
                ->title(__('Email Sent'))
                ->body(__('The document has been sent to :email', ['email' => $data['to']]))
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::warning('Filament docs send email action failed.', [
                'doc_id' => $record->getKey(),
                'recipient' => $data['to'] ?? null,
                'template_id' => $data['template_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title(__('Email Failed'))
                ->body(__('Failed to send the document. Please try again.'))
                ->danger()
                ->send();
        }
    }

    private static function getRecipientEmail(Doc $doc): ?string
    {
        $customerData = $doc->customer_data;

        return is_array($customerData) ? ($customerData['email'] ?? null) : null;
    }

    private static function getRecipientName(Doc $doc): ?string
    {
        $customerData = $doc->customer_data;

        return is_array($customerData) ? ($customerData['name'] ?? null) : null;
    }
}
