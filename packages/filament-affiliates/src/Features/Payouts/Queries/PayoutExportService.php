<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionIntegrity;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutExportRow;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliationQueries;
use AIArmada\Affiliates\Features\Payouts\Api\SettlementPayoutRow;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\FilamentAffiliates\Contracts\PayoutPdfRenderer;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use League\Csv\Writer;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayoutExportService
{
    public function downloadCsv(Model $payout): StreamedResponse
    {
        $payout = $this->resolveOwnerScopedPayout($payout);

        $reference = $payout->getAttribute('reference');
        $filename = $this->sanitizeFilename(is_string($reference) ? $reference : null, 'csv');

        return response()->streamDownload(
            function () use ($payout): void {
                $stream = fopen('php://output', 'wb');

                if ($stream === false) {
                    throw new RuntimeException('The CSV output stream could not be opened.');
                }

                $csv = Writer::createFromStream($stream);
                $csv->insertOne($this->getHeaders());

                foreach ($this->conversionRows($payout) as $conversion) {
                    $csv->insertOne($this->getRowData($conversion));
                }
            },
            $filename,
            ['Content-Type' => 'text/csv']
        );
    }

    public function downloadSettlementCsv(?string $startDate = null, ?string $endDate = null): StreamedResponse
    {
        $settlement = app(PayoutReconciliationQueries::class)->settlementExport($startDate, $endDate);
        $rows = $this->buildSettlementData($settlement['rows'], $settlement['report']);

        return response()->streamDownload(
            function () use ($rows): void {
                $stream = fopen('php://output', 'wb');

                if ($stream === false) {
                    throw new RuntimeException('The CSV output stream could not be opened.');
                }

                $csv = Writer::createFromStream($stream);

                foreach ($rows as $row) {
                    $csv->insertOne($row);
                }
            },
            'settlement-summary.csv',
            ['Content-Type' => 'text/csv']
        );
    }

    public function downloadExcel(Model $payout): StreamedResponse
    {
        $payout = $this->resolveOwnerScopedPayout($payout);

        $data = $this->buildExportData($payout);
        $reference = $payout->getAttribute('reference');
        $filename = $this->sanitizeFilename(is_string($reference) ? $reference : null, 'xlsx');

        return response()->streamDownload(
            function () use ($data): void {
                $writer = new XlsxWriter;
                $writer->openToFile('php://output');

                try {
                    foreach ($data as $row) {
                        $writer->addRow(Row::fromValues(array_values($row)));
                    }
                } finally {
                    $writer->close();
                }
            },
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    public function downloadPdf(Model $payout): StreamedResponse
    {
        $payout = $this->resolveOwnerScopedPayout($payout);

        $data = $this->buildExportData($payout);
        $reference = $payout->getAttribute('reference');
        $filename = $this->sanitizeFilename(is_string($reference) ? $reference : null, 'pdf');

        $html = $this->buildPdfHtml($payout, $data);
        $bytes = app(PayoutPdfRenderer::class)->render($html);

        return response()->streamDownload(
            static fn () => print $bytes,
            $filename,
            ['Content-Type' => 'application/pdf']
        );
    }

    private function resolveOwnerScopedPayout(Model $payout): Model
    {
        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return $payout->exists
                ? $payoutClass::query()->whereKey($payout->getKey())->firstOrFail()
                : $payout;
        }

        return OwnerUiScope::apply($payoutClass::query(), includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal())
            ->whereKey($payout->getKey())
            ->firstOrFail();
    }

    /**
     * Stream conversion rows for the payout without hydrating them all at once.
     *
     * @return iterable<int, PayoutExportRow>
     */
    private function conversionRows(Model $payout): iterable
    {
        $ownerType = $payout->getAttribute('owner_type');
        $ownerId = $payout->getAttribute('owner_id');

        return app(PayoutConversionIntegrity::class)->exportRows(
            (string) $payout->getKey(),
            is_string($ownerType) ? $ownerType : null,
            is_scalar($ownerId) ? (string) $ownerId : null,
            spl_object_id($payout->getConnection()),
        );
    }

    /**
     * Get export headers.
     *
     * @return array<string>
     */
    private function getHeaders(): array
    {
        return [
            'Affiliate Code',
            'Reference',
            'Commission Amount',
            'Currency',
            'Status',
            'Conversion Date',
        ];
    }

    /**
     * Get row data for a conversion.
     *
     * @return array<string>
     */
    private function getRowData(PayoutExportRow $conversion): array
    {
        return [
            $this->sanitizeCell((string) $conversion->affiliateCode),
            $this->sanitizeCell((string) $conversion->externalReference),
            $this->sanitizeCell(MoneyFormatter::decimalFromMinor((int) $conversion->commissionMinor, (string) $conversion->currency)),
            $this->sanitizeCell((string) $conversion->currency),
            $this->sanitizeCell($conversion->status),
            $this->sanitizeCell($conversion->createdAt ?? ''),
        ];
    }

    private function sanitizeCell(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $first = $value[0];

        if (in_array($first, ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    private function sanitizeFilename(?string $reference, string $extension): string
    {
        $base = (string) preg_replace('/[^A-Za-z0-9\-_]+/', '_', (string) $reference);
        $base = mb_trim($base, '_');

        if ($base === '') {
            $base = 'payout';
        }

        return mb_substr($base, 0, 120) . '.' . $extension;
    }

    /**
     * @param  iterable<int, SettlementPayoutRow>  $payouts
     * @param  array<string, mixed>  $report
     * @return array<int, array<string>>
     */
    private function buildSettlementData(iterable $payouts, array $report): array
    {
        $rows = [[
            'Reference',
            'Payee',
            'Amount',
            'Currency',
            'Status',
            'Conversions',
            'Created',
        ]];

        foreach ($payouts as $payout) {
            $rows[] = [
                $this->sanitizeCell($payout->reference),
                $this->sanitizeCell($payout->payeeCode),
                $this->sanitizeCell(MoneyFormatter::decimalFromMinor($payout->totalMinor, $payout->currency)),
                $this->sanitizeCell($payout->currency),
                $this->sanitizeCell($payout->status),
                $this->sanitizeCell((string) $payout->conversionCount),
                $this->sanitizeCell($payout->createdAt ?? ''),
            ];
        }

        $rows[] = [];
        $rows[] = ['Leg Currency', 'Payouts', 'Leg Total', '', '', '', ''];

        foreach ($report['by_currency'] ?? [] as $currency => $leg) {
            $rows[] = [
                $this->sanitizeCell((string) $currency),
                $this->sanitizeCell((string) ($leg['count'] ?? 0)),
                $this->sanitizeCell(MoneyFormatter::decimalFromMinor((int) ($leg['total_minor'] ?? 0), (string) $currency)),
                '', '', '', '',
            ];
        }

        $summary = $report['summary'] ?? [];
        $conversion = $summary['conversion'] ?? null;

        if (($summary['converted'] ?? false) && is_array($conversion)) {
            $rows[] = [];
            $rows[] = [
                $this->sanitizeCell('CONVERTED TOTAL'),
                $this->sanitizeCell((string) ($summary['currency'] ?? '')),
                $this->sanitizeCell(MoneyFormatter::decimalFromMinor((int) ($summary['total_amount_minor'] ?? 0), (string) ($summary['currency'] ?? 'MYR'))),
                $this->sanitizeCell(sprintf(
                    'rates as of %s (%s)',
                    (string) ($conversion['as_of'] ?? ''),
                    (string) ($conversion['source'] ?? ''),
                )),
                '', '', '',
            ];
        }

        return $rows;
    }

    /**
     * Build export data array.
     *
     * @return array<int, array<string>>
     */
    private function buildExportData(Model $payout): array
    {
        $data = [$this->getHeaders()];

        foreach ($this->conversionRows($payout) as $conversion) {
            $data[] = $this->getRowData($conversion);
        }

        return $data;
    }

    /**
     * Build HTML content for PDF generation.
     *
     * @param  array<int, array<string>>  $data
     */
    private function buildPdfHtml(Model $payout, array $data): string
    {
        $headers = array_shift($data);
        $rows = $data;

        $totalCommissionMinor = (int) $payout->getAttribute('total_minor');
        $conversionCount = count($rows);
        $currencyValue = $payout->getAttribute('currency');
        $currency = is_string($currencyValue) && $currencyValue !== '' ? $currencyValue : 'MYR';
        $formattedTotalCommission = MoneyFormatter::formatMinor($totalCommissionMinor, $currency);

        $referenceValue = $payout->getAttribute('reference');
        $reference = htmlspecialchars(is_string($referenceValue) ? $referenceValue : '', ENT_QUOTES, 'UTF-8');
        $status = htmlspecialchars($this->getStatusValue($payout), ENT_QUOTES, 'UTF-8');
        $createdAt = $payout->getAttribute('created_at');
        $generated = htmlspecialchars($createdAt instanceof DateTimeInterface ? $createdAt->format('Y-m-d H:i:s') : '—', ENT_QUOTES, 'UTF-8');
        $total = htmlspecialchars($formattedTotalCommission, ENT_QUOTES, 'UTF-8');

        $html = <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Payout Report - {$reference}</title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 12px; margin: 20px; }
        h1 { color: #333; font-size: 18px; }
        .meta { margin-bottom: 20px; }
        .meta p { margin: 5px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th { background: #f5f5f5; text-align: left; padding: 8px; border: 1px solid #ddd; }
        td { padding: 8px; border: 1px solid #ddd; }
        .total { font-weight: bold; background: #f9f9f9; }
        tr:nth-child(even) { background: #fafafa; }
    </style>
</head>
<body>
    <h1>Affiliate Payout Report</h1>
    <div class="meta">
        <p><strong>Reference:</strong> {$reference}</p>
        <p><strong>Status:</strong> {$status}</p>
        <p><strong>Generated:</strong> {$generated}</p>
        <p><strong>Total Conversions:</strong> {$conversionCount}</p>
        <p><strong>Total Amount:</strong> {$total}</p>
    </div>
    <table>
        <thead>
            <tr>
HTML;

        foreach ($headers ?? [] as $header) {
            $html .= sprintf('<th>%s</th>', htmlspecialchars((string) $header));
        }

        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= sprintf('<td>%s</td>', htmlspecialchars((string) $cell));
            }
            $html .= '</tr>';
        }

        $html .= <<<'HTML'
        </tbody>
    </table>
</body>
</html>
HTML;

        return $html;
    }

    private function getStatusValue(Model $payout): string
    {
        return $this->stringifyStatus($payout->getAttribute('status'));
    }

    private function stringifyStatus(mixed $status): string
    {
        if ($status instanceof BackedEnum) {
            return (string) $status->value;
        }

        if (is_object($status) && method_exists($status, 'getValue')) {
            /** @var mixed $value */
            $value = $status->getValue();

            return (string) $value;
        }

        return (string) $status;
    }
}
