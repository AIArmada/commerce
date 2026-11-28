<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource\Pages;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Queries\CustomerInvoicesQuery;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\UnifiedInvoice;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource\UnifiedInvoiceRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class ListInvoices extends ListRecords
{
    protected static string $resource = UnifiedInvoiceResource::class;

    /**
     * @var Collection<int, UnifiedInvoice>|null
     */
    protected ?Collection $allInvoices = null;

    protected function makeTable(): Table
    {
        $table = parent::makeTable();

        return $table
            ->records(fn (?array $filters, ?string $search, array $sort): array => $this->recordsForTable($filters ?? [], $search, $sort))
            ->paginated(false)
            ->recordUrl(null)
            ->defaultSort('date', 'desc');
    }

    public function getTabs(): array
    {
        $detector = app(GatewayDetector::class);
        $gateways = $detector->availableGateways();

        $tabs = [
            'all' => Tab::make(__('filament-cashier::subscriptions.tabs.all'))
                ->badge(fn () => $this->getAllInvoices()->count()),
        ];

        foreach ($gateways as $gateway) {
            $tabs[$gateway] = Tab::make($detector->getLabel($gateway))
                ->badge(fn () => $this->getAllInvoices()->filter(fn (UnifiedInvoice $invoice): bool => $invoice->gateway === $gateway)->count())
                ->badgeColor($detector->getColor($gateway))
                ->icon($detector->getIcon($gateway));
        }

        return $tabs;
    }

    public function getTableRecordKey(Model | array | UnifiedInvoice $record): string
    {
        if (is_array($record)) {
            return ($record['gateway'] ?? 'unknown') . '-' . ($record['id'] ?? 'unknown');
        }

        if ($record instanceof UnifiedInvoice) {
            return $record->gateway . '-' . $record->id;
        }

        return parent::getTableRecordKey($record);
    }

    /**
     * Get all invoices across all gateways through their gateway clients.
     *
     * @return Collection<int, UnifiedInvoice>
     */
    protected function getAllInvoices(): Collection
    {
        if ($this->allInvoices !== null) {
            return $this->allInvoices;
        }

        $user = auth()->user();

        if (! $user instanceof BillableContract || ! $user instanceof Model) {
            $this->allInvoices = collect();

            return $this->allInvoices;
        }

        $this->allInvoices = app(CustomerInvoicesQuery::class)->unified($user, 100);

        return $this->allInvoices;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{0: string|null, 1: string|null}  $sort
     * @return array<int, UnifiedInvoiceRecord>
     */
    protected function recordsForTable(array $filters, ?string $search, array $sort): array
    {
        $invoices = $this->getFilteredInvoices($filters);
        $search = is_string($search) ? mb_trim(mb_strtolower($search)) : '';

        if ($search !== '') {
            $invoices = $invoices->filter(fn (UnifiedInvoice $invoice): bool => str_contains(
                mb_strtolower(implode(' ', [
                    $invoice->number,
                    $invoice->gateway,
                    $invoice->userId,
                ])),
                $search,
            ));
        }

        [$sortColumn, $sortDirection] = [$sort[0] ?? null, $sort[1] ?? null];

        if (is_string($sortColumn) && in_array($sortColumn, ['date', 'number', 'paidAt'], true)) {
            $invoices = $sortDirection === 'desc'
                ? $invoices->sortByDesc(fn (UnifiedInvoice $invoice): mixed => $invoice->{$sortColumn})
                : $invoices->sortBy(fn (UnifiedInvoice $invoice): mixed => $invoice->{$sortColumn});
        }

        return $invoices
            ->values()
            ->map(fn (UnifiedInvoice $invoice): UnifiedInvoiceRecord => UnifiedInvoiceRecord::fromUnified($invoice))
            ->all();
    }

    /**
     * Filter invoices based on active tab and filters.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, UnifiedInvoice>
     */
    protected function getFilteredInvoices(array $filters = []): Collection
    {
        $invoices = $this->getAllInvoices();
        $activeTab = $this->activeTab;

        if ($activeTab && $activeTab !== 'all') {
            $invoices = $invoices->filter(fn (UnifiedInvoice $invoice): bool => $invoice->gateway === $activeTab);
        }

        $gateway = $filters['gateway']['value'] ?? null;

        if (is_string($gateway) && $gateway !== '') {
            $invoices = $invoices->filter(fn (UnifiedInvoice $invoice): bool => $invoice->gateway === $gateway);
        }

        $status = $filters['status']['value'] ?? null;

        if (is_string($status) && $status !== '') {
            $invoices = $invoices->filter(
                fn (UnifiedInvoice $inv) => $inv->status->value === $status
            );
        }

        return $invoices->values();
    }
}
