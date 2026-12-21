<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Shipments\Api\PrintableLabel;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use Filament\Actions\Action;
use Filament\Actions\Action as NotificationAction;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Component;
use Throwable;

class PrintLabelAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->name('print_label')
            ->label('Print Label')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (Shipment $record): bool => $record->tracking_number !== null)
            ->authorize(fn (Shipment $record): bool => Filament::auth()->user()?->can('printLabel', $record) ?? false)
            ->action(function (Shipment $record, Component $livewire): mixed {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('printLabel', $record), 403);

                try {
                    $url = AbsoluteHttpUrl::normalize(app(PrintableLabel::class)->url((string) $record->getKey(), $user->getAuthIdentifier()));

                    if ($url !== null) {
                        $livewire->js('window.open(' . json_encode($url) . ', "_blank", "noopener,noreferrer")');

                        return null;
                    }

                    Notification::make()
                        ->title('Label Not Available')
                        ->body('Label URL is not available for this shipment.')
                        ->warning()
                        ->send();

                    return null;
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Label Generation Failed')
                        ->body('Unable to generate label. Please try again or check logs.')
                        ->danger()
                        ->send();

                    return null;
                }
            });
    }

    public static function make(?string $name = null): static
    {
        return parent::make($name ?? 'print_label');
    }

    public static function bulkAction(?string $name = null): BulkAction
    {
        return BulkAction::make($name ?? 'bulk_print_labels')
            ->label('Print Labels')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->deselectRecordsAfterCompletion()
            ->authorize(fn (): bool => FilamentGate::allows(PermissionKey::forModel(Shipment::class, 'printLabel'))
                && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(Shipment::class)))
            ->authorizeIndividualRecords('printLabel')
            ->requiresConfirmation()
            ->modalHeading('Print Shipping Labels')
            ->modalDescription('Generate and print labels for selected shipments.')
            ->modalSubmitActionLabel('Print All')
            ->action(function (Collection $records, Component $livewire): void {
                $user = Filament::auth()->user();

                if ($user === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to print labels.')
                        ->danger()
                        ->send();

                    return;
                }

                abort_unless(
                    FilamentGate::allowsFor($user, PermissionKey::forModel(Shipment::class, 'printLabel'))
                        && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(Shipment::class)),
                    403,
                );

                $labelApi = app(PrintableLabel::class);
                $labels = [];
                $errors = [];

                foreach ($records as $record) {
                    if (! $record instanceof Shipment || ! $record->exists || $record->tracking_number === null) {
                        continue;
                    }

                    if (! $user->can('printLabel', $record)) {
                        continue;
                    }

                    try {
                        $url = AbsoluteHttpUrl::normalize($labelApi->url((string) $record->getKey(), $user->getAuthIdentifier()));

                        if ($url !== null) {
                            $labels[] = [
                                'tracking' => $record->tracking_number,
                                'carrier' => $record->carrier_code,
                                'url' => $url,
                            ];

                            continue;
                        }

                        $errors[] = "{$record->tracking_number}: no label content";
                    } catch (Throwable $e) {
                        report($e);
                        $errors[] = "{$record->tracking_number}: label generation failed. Please try again or check logs.";
                    }
                }

                if (count($labels) === 0 && count($errors) === 0) {
                    Notification::make()
                        ->title('No Printable Labels')
                        ->body('None of the selected shipments have printable labels.')
                        ->warning()
                        ->send();

                    return;
                }

                if (count($labels) === 1 && count($errors) === 0) {
                    $livewire->js('window.open(' . json_encode((string) $labels[0]['url']) . ', "_blank", "noopener,noreferrer")');

                    Notification::make()
                        ->title('Label Ready')
                        ->body("Opening label for {$labels[0]['tracking']} in new tab.")
                        ->success()
                        ->send();

                    return;
                }

                if (count($labels) > 0) {
                    Notification::make()
                        ->title('Labels Generated')
                        ->body(count($labels) . ' label(s) ready. Click each to open.')
                        ->success()
                        ->send();

                    foreach ($labels as $label) {
                        $carrierName = ucfirst($label['carrier']);

                        Notification::make()
                            ->title("{$carrierName}: {$label['tracking']}")
                            ->body('Click to open shipping label')
                            ->actions([
                                NotificationAction::make('open')
                                    ->label('Open Label')
                                    ->url($label['url'], true),
                            ])
                            ->persistent()
                            ->send();
                    }
                }

                if (count($errors) > 0) {
                    Notification::make()
                        ->title('Some Labels Failed')
                        ->body(implode("\n", array_slice($errors, 0, 5)))
                        ->warning()
                        ->send();
                }
            });
    }
}
