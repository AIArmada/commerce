<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages;

use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\FilamentDocs\Resources\DocTemplateResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final class ViewDocTemplate extends ViewRecord
{
    protected static string $resource = DocTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->icon(Heroicon::OutlinedPencil),

            Actions\Action::make('set_default')
                ->label('Set as Default')
                ->icon(Heroicon::OutlinedStar)
                ->color('warning')
                ->authorize(fn (Model $record): bool => DocTemplateResource::canEdit($record))
                ->visible(fn (Model $record): bool => ! (bool) $record->getAttribute('is_default'))
                ->requiresConfirmation()
                ->action(function (Model $record): void {
                    abort_unless(DocTemplateResource::canEdit($record), 403);
                    app(TemplatesApi::class)->setDefaultTemplate((string) $record->getKey());
                    Notification::make()
                        ->title('Template set as default')
                        ->success()
                        ->send();
                }),

            Actions\Action::make('delete')
                ->authorize(fn (Model $record): bool => DocTemplateResource::canDelete($record))
                ->label('Delete')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->requiresConfirmation()
                ->action(function (Model $record): void {
                    abort_unless(DocTemplateResource::canDelete($record), 403);
                    app(TemplatesApi::class)->deleteTemplate((string) $record->getKey());
                }),
        ];
    }
}
