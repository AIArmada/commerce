<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource;

use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\InvoiceStatus;
use AIArmada\Cashier\Support\UnifiedInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * In-memory Eloquent record used only inside Filament's table seam.
 *
 * Invoices are gateway DTOs. The list data source keeps the original DTO on
 * this wrapper so row actions can revalidate accessibility against the
 * authenticated billable before exposing a PDF or exporting a row.
 *
 * @property string $id
 * @property string $gateway
 * @property string $userId
 * @property string $number
 * @property int $amount
 * @property string $currency
 * @property InvoiceStatus $status
 * @property CarbonImmutable $date
 * @property CarbonImmutable|null $dueDate
 * @property CarbonImmutable|null $paidAt
 * @property string|null $pdfUrl
 */
final class UnifiedInvoiceRecord extends Model
{
    /** @var list<string> */
    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $primaryKey = 'id';

    protected $table = 'unified_invoices';

    public ?UnifiedInvoice $invoice = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => InvoiceStatus::class,
            'date' => 'immutable_datetime',
            'dueDate' => 'immutable_datetime',
            'paidAt' => 'immutable_datetime',
        ];
    }

    public static function fromUnified(UnifiedInvoice $invoice): self
    {
        $record = new self;
        $record->invoice = $invoice;
        $record->forceFill([
            'id' => $invoice->id,
            'gateway' => $invoice->gateway,
            'userId' => $invoice->userId,
            'number' => $invoice->number,
            'amount' => $invoice->amount,
            'currency' => $invoice->currency,
            'status' => $invoice->status,
            'date' => $invoice->date,
            'dueDate' => $invoice->dueDate,
            'paidAt' => $invoice->paidAt,
            'pdfUrl' => $invoice->pdfUrl,
        ]);

        $record->syncOriginal();

        return $record;
    }

    public function getKey()
    {
        return $this->gateway . '-' . $this->id;
    }

    public function formattedAmount(): string
    {
        return $this->invoice?->formattedAmount() ?? (string) $this->getAttribute('amount');
    }

    public function isAccessibleTo(Model $user): bool
    {
        return $this->invoice?->isAccessibleTo($user) ?? false;
    }

    /**
     * @return array{label: string, icon: string, color: string, dashboard_url: string}
     */
    public function gatewayConfig(): array
    {
        return app(GatewayDetector::class)->getGatewayConfig((string) $this->gateway);
    }

    public function externalDashboardUrl(): string
    {
        return $this->invoice?->externalDashboardUrl() ?? '';
    }
}
