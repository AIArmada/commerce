<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class UnifiedInvoice
{
    public function __construct(
        public string $id,
        public string $gateway,
        public string $userId,
        public string $number,
        public int $amount,
        public string $currency,
        public InvoiceStatus $status,
        public CarbonImmutable $date,
        public ?CarbonImmutable $dueDate,
        public ?CarbonImmutable $paidAt,
        public ?string $pdfUrl,
        public object $original,
    ) {}

    public static function fromStripe(object $invoice, string $userId): self
    {
        $invoiceDate = $invoice->date();
        $dueDate = $invoice->dueDate();

        return new self(
            id: $invoice->id,
            gateway: 'stripe',
            userId: $userId,
            number: $invoice->number ?? $invoice->id,
            amount: (int) $invoice->rawTotal(),
            currency: mb_strtoupper($invoice->currency ?? config('cashier.currency', 'MYR')),
            status: self::normalizeStripeStatus($invoice),
            date: $invoiceDate instanceof CarbonImmutable ? $invoiceDate : CarbonImmutable::parse($invoiceDate),
            dueDate: $dueDate instanceof CarbonImmutable ? $dueDate : ($dueDate ? CarbonImmutable::parse($dueDate) : null),
            paidAt: self::resolveStripePaidAt($invoice),
            pdfUrl: $invoice->asStripeInvoice()->invoice_pdf ?? null,
            original: $invoice,
        );
    }

    public static function fromChip(object $invoice, string $userId): self
    {
        $createdAt = $invoice->created_at ?? CarbonImmutable::now();

        return new self(
            id: (string) ($invoice->id ?? $invoice->getKey()),
            gateway: 'chip',
            userId: $userId,
            number: $invoice->reference ?? $invoice->id ?? '',
            amount: (int) ($invoice->amount ?? 0),
            currency: mb_strtoupper((string) ($invoice->currency ?? config('cashier.gateways.chip.currency', config('cashier.currency', 'MYR')))),
            status: self::normalizeChipStatus($invoice),
            date: $createdAt instanceof CarbonImmutable ? $createdAt : CarbonImmutable::parse($createdAt),
            dueDate: null,
            paidAt: isset($invoice->paid_at) ? CarbonImmutable::parse($invoice->paid_at) : null,
            pdfUrl: $invoice->pdf_url ?? null,
            original: $invoice,
        );
    }

    public static function fromGateway(InvoiceContract $invoice, string $userId): self
    {
        $original = $invoice->asGatewayInvoice();

        if (! is_object($original)) {
            throw new InvalidArgumentException('A gateway invoice must expose its underlying object.');
        }

        $date = $invoice->date();
        $dueDate = $invoice->dueDate();

        return new self(
            id: $invoice->id(),
            gateway: $invoice->gateway(),
            userId: $userId,
            number: $invoice->number() ?? $invoice->id(),
            amount: $invoice->rawTotal(),
            currency: mb_strtoupper($invoice->currency()),
            status: self::normalizeContractStatus($invoice),
            date: $date instanceof CarbonImmutable ? $date : CarbonImmutable::parse($date),
            dueDate: $dueDate instanceof CarbonImmutable ? $dueDate : ($dueDate ? CarbonImmutable::parse($dueDate) : null),
            paidAt: self::resolveContractPaidAt($invoice, $original),
            pdfUrl: $invoice->pdfUrl(),
            original: $original,
        );
    }

    public function isAccessibleTo(Model $user): bool
    {
        $key = $user->getKey();

        return $key !== null && (string) $key === $this->userId;
    }

    public function formattedAmount(): string
    {
        return MoneyFormatter::formatMinor($this->amount, $this->currency);
    }

    /**
     * @return array{label: string, icon: string, color: string, dashboard_url: string}
     */
    public function gatewayConfig(): array
    {
        return app(GatewayDetector::class)->getGatewayConfig($this->gateway);
    }

    public function externalDashboardUrl(): string
    {
        $baseUrl = $this->gatewayConfig()['dashboard_url'];

        return match ($this->gateway) {
            'stripe' => "{$baseUrl}/invoices/{$this->id}",
            'chip' => "{$baseUrl}/purchases/{$this->id}",
            default => $baseUrl,
        };
    }

    private static function normalizeStripeStatus(object $invoice): InvoiceStatus
    {
        if ($invoice->paid) {
            return InvoiceStatus::Paid;
        }

        $status = $invoice->asStripeInvoice()->status ?? 'open';

        return match ($status) {
            'paid' => InvoiceStatus::Paid,
            'open' => InvoiceStatus::Open,
            'draft' => InvoiceStatus::Draft,
            'void' => InvoiceStatus::Void,
            'uncollectible' => InvoiceStatus::Uncollectible,
            default => InvoiceStatus::Open,
        };
    }

    private static function normalizeChipStatus(object $invoice): InvoiceStatus
    {
        $status = $invoice->status ?? 'pending';

        return match ($status) {
            'paid', 'success', 'completed' => InvoiceStatus::Paid,
            'pending', 'open' => InvoiceStatus::Open,
            'failed', 'error' => InvoiceStatus::Void,
            default => InvoiceStatus::Open,
        };
    }

    private static function normalizeContractStatus(InvoiceContract $invoice): InvoiceStatus
    {
        return match (true) {
            $invoice->isPaid() => InvoiceStatus::Paid,
            $invoice->isVoid() => InvoiceStatus::Void,
            $invoice->isDraft() => InvoiceStatus::Draft,
            mb_strtolower($invoice->status()) === 'uncollectible' => InvoiceStatus::Uncollectible,
            $invoice->isOpen() => InvoiceStatus::Open,
            default => InvoiceStatus::Open,
        };
    }

    private static function resolveStripePaidAt(object $invoice): ?CarbonImmutable
    {
        if (! ($invoice->paid ?? false)) {
            return null;
        }

        $paidAt = $invoice->asStripeInvoice()->status_transitions?->paid_at ?? null;

        if (! is_numeric($paidAt)) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp((int) $paidAt);
    }

    private static function resolveContractPaidAt(InvoiceContract $invoice, object $original): ?CarbonImmutable
    {
        if (! $invoice->isPaid()) {
            return null;
        }

        $transitions = $original->status_transitions ?? null;
        $paidAt = is_object($transitions) ? ($transitions->paid_at ?? null) : null;
        $paidAt ??= $original->paid_at ?? null;

        if ($paidAt instanceof CarbonImmutable) {
            return $paidAt;
        }

        if ($paidAt instanceof DateTimeInterface) {
            return CarbonImmutable::instance($paidAt);
        }

        if (is_numeric($paidAt)) {
            return CarbonImmutable::createFromTimestamp((int) $paidAt);
        }

        if (is_string($paidAt) && $paidAt !== '') {
            return CarbonImmutable::parse($paidAt);
        }

        return null;
    }
}
