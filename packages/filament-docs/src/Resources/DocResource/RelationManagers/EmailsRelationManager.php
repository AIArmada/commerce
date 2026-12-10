<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\FilamentDocs\Support\DocPermissions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class EmailsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'emails';

    protected static ?string $recordTitleAttribute = 'recipient_email';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('recipient_email')
            ->columns([
                TextColumn::make('recipient_email')
                    ->label('Recipient')
                    ->searchable(),

                TextColumn::make('subject')
                    ->limit(40)
                    ->searchable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'sent' => 'success',
                        'queued' => 'warning',
                        'failed' => 'danger',
                        'bounced' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('sent_at')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('open_count')
                    ->label('Opens')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'gray'),

                TextColumn::make('click_count')
                    ->label('Clicks')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'info' : 'gray'),

                TextColumn::make('opened_at')
                    ->label('First Open')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'queued' => 'Queued',
                        'sent' => 'Sent',
                        'failed' => 'Failed',
                        'bounced' => 'Bounced',
                    ]),
            ])
            ->recordActions([
                Action::make('resend')
                    ->authorize(fn (): bool => DocPermissions::allows(DocPermissions::DOCUMENT, 'update'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(function (Model $record): void {
                        $doc = $record->getRelationValue('doc');

                        if (! $doc instanceof Model) {
                            throw new NotFoundHttpException('Document not found.');
                        }

                        DocsOwnerScope::assertCanMutateRecord($record, 'Email not found.');
                        DocsOwnerScope::assertCanMutateRecord($doc, 'Document not found.');

                        $recipientEmail = $record->getAttribute('recipient_email');
                        $recipientName = $record->getAttribute('recipient_name');

                        app(DeliveryApi::class)->sendDocumentEmail(
                            docId: (string) $doc->getKey(),
                            recipientEmail: is_string($recipientEmail) ? $recipientEmail : '',
                            recipientName: is_string($recipientName) ? $recipientName : null,
                        );

                        Notification::make()
                            ->title('Email queued')
                            ->success()
                            ->send();
                    }),
                ViewAction::make(),
            ])
            ->defaultSort('sent_at', 'desc');
    }
}
