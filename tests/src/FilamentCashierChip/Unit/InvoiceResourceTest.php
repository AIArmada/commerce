<?php

declare(strict_types=1);

use AIArmada\FilamentCashierChip\Resources\InvoiceResource\Pages\ListInvoices;

it('does not hardcode admin dashboard route in invoice list page', function (): void {
    $listInvoicesPath = (new ReflectionClass(ListInvoices::class))->getFileName();

    expect($listInvoicesPath)->not->toBeFalse();

    if (! is_string($listInvoicesPath)) {
        return;
    }

    $source = file_get_contents($listInvoicesPath);

    expect($source)->toBeString();
    expect($source)->not->toContain('filament.admin.pages.billing-dashboard');
    expect($source)->toContain('pages.cashier-chip-dashboard');
});
