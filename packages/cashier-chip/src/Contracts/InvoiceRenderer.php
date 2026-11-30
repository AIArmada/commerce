<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Contracts;

use AIArmada\CashierChip\Data\InvoiceRenderData;

interface InvoiceRenderer
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    public function render(InvoiceRenderData $invoice, array $data = [], array $options = []): string;

    public function paperSize(): string;
}
