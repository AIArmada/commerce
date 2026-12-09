<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources\CartResource\Pages;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Support\CartMoney;
use AIArmada\FilamentCart\EntryPoints\Http\DownloadCart;
use AIArmada\FilamentCart\Resources\CartResource;
use AIArmada\FilamentVouchers\Extensions\CartVoucherActions;
use AIArmada\FilamentVouchers\Widgets\AppliedVouchersWidget;
use AIArmada\FilamentVouchers\Widgets\QuickApplyVoucherWidget;
use AIArmada\FilamentVouchers\Widgets\VoucherSuggestionsWidget;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final class ViewCart extends ViewRecord
{
    protected static string $resource = CartResource::class;

    public function getTitle(): string
    {
        \assert($this->record instanceof Model);

        return 'Cart: ' . (string) $this->record->getAttribute('identifier');
    }

    public function getSubheading(): string
    {
        \assert($this->record instanceof Model);

        $summary = app(SnapshotsApi::class)->cartSummary((string) $this->record->getKey());

        if ($summary->itemsCount === 0 || $summary->quantity === 0) {
            return 'This cart is empty';
        }

        $text = "{$summary->itemsCount} " . str('item')->plural($summary->itemsCount) .
            " ({$summary->quantity} " . str('unit')->plural($summary->quantity) . ')';

        $text .= ' • Subtotal ' . CartMoney::formatMinor($summary->subtotal, $summary->currency);

        if ($summary->savings > 0) {
            $text .= ' • Savings ' . CartMoney::formatMinor($summary->savings, $summary->currency);
        }

        $text .= ' • Total ' . CartMoney::formatMinor($summary->total, $summary->currency);

        return $text;
    }

    protected function getHeaderActions(): array
    {
        $actions = [];

        if (class_exists(CartVoucherActions::class)) {
            $actions[] = CartVoucherActions::applyVoucher();
            $actions[] = CartVoucherActions::showAppliedVouchers();
        }

        $actions[] = Actions\Action::make('clear_cart')
            ->authorize(fn (): bool => $this->record instanceof Model && CartResource::canEdit($this->record))
            ->label('Clear Cart')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Clear Cart')
            ->modalDescription('Are you sure you want to clear all items from this cart? This action cannot be undone.')
            ->action(function (): void {
                \assert($this->record instanceof Model);
                app(SnapshotsApi::class)->clearLiveCart((string) $this->record->getKey());
                $this->redirect($this->getResource()::getUrl('view', ['record' => $this->record]));
            })
            ->visible(fn (): bool => $this->record instanceof Model
                && (int) $this->record->getAttribute('items_count') > 0
                && (int) $this->record->getAttribute('quantity') > 0);

        $actions[] = Actions\Action::make('export_cart')
            ->authorize(fn (): bool => $this->record instanceof Model && CartResource::canView($this->record))
            ->label('Export Cart')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('info')
            ->action(function () {
                \assert($this->record instanceof Model);

                return app(DownloadCart::class)->download((string) $this->record->getKey());
            });

        $actions[] = Actions\Action::make('delete_cart')
            ->authorize(fn (): bool => $this->record instanceof Model && CartResource::canDelete($this->record))
            ->label('Delete Cart')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete Cart')
            ->modalDescription('This will delete the live cart and its synchronized snapshot.')
            ->action(function (): void {
                \assert($this->record instanceof Model);
                app(SnapshotsApi::class)->destroyLiveCart((string) $this->record->getKey());
                $this->redirect($this->getResource()::getUrl('index'));
            });

        return $actions;
    }

    protected function getHeaderWidgets(): array
    {
        $widgets = [];

        if (class_exists(AppliedVouchersWidget::class)) {
            $widgets[] = AppliedVouchersWidget::class;
        }

        return $widgets;
    }

    protected function getFooterWidgets(): array
    {
        $widgets = [];

        if (class_exists(QuickApplyVoucherWidget::class)) {
            $widgets[] = QuickApplyVoucherWidget::class;
        }

        if (class_exists(VoucherSuggestionsWidget::class)) {
            $widgets[] = VoucherSuggestionsWidget::class;
        }

        return $widgets;
    }
}
