<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\CustomerPortal\Pages;

use AIArmada\Cashier\Queries\CustomerInvoicesQuery;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

final class ViewInvoices extends Page
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentText;

    /** @var view-string */
    protected string $view = 'filament-cashier::customer-portal.view-invoices';

    #[Locked]
    public int $limit = 50;

    #[Locked]
    public bool $hasMoreInvoices = false;

    private const int DEFAULT_LOAD_MORE_INCREMENT = 50;

    private const int MAX_LOAD_MORE_INCREMENT = 50;

    private const int MAX_LIMIT = 200;

    public static function getNavigationLabel(): string
    {
        return __('filament-cashier::portal.invoices.title');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-cashier.billing_portal.navigation_sort.invoices');
    }

    public function getTitle(): string
    {
        return __('filament-cashier::portal.invoices.title');
    }

    public function loadMoreInvoices(int $increment = self::DEFAULT_LOAD_MORE_INCREMENT): void
    {
        $this->limit = min(
            self::MAX_LIMIT,
            $this->limit + min(max(1, $increment), self::MAX_LOAD_MORE_INCREMENT),
        );
    }

    /**
     * @return Collection<int, array{id: string, gateway: string, number: string, amount: string, date: string, status: string, download_url: string|null}>
     */
    public function getInvoices(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof Model) {
            $this->hasMoreInvoices = false;

            return collect();
        }

        $limit = min(max(1, $this->limit), self::MAX_LIMIT);
        $lookahead = $limit < self::MAX_LIMIT ? 1 : 0;
        $invoices = app(CustomerInvoicesQuery::class)->getForUser($user, $limit + $lookahead);
        $this->hasMoreInvoices = $lookahead === 1 && $invoices->count() > $limit;

        return $invoices->take($limit)->values();
    }
}
