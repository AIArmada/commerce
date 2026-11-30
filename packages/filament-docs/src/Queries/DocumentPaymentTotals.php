<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Overdue;
use Illuminate\Database\Eloquent\Builder;

final readonly class DocumentPaymentTotals
{
    public static function paidMinor(Doc $document): int
    {
        $record = self::withPaidMinor(OwnerUiScope::apply(Doc::query(), includeGlobal: false))
            ->whereKey($document->getKey())->firstOrFail();

        return (int) $record->getAttribute('paid_minor');
    }

    public static function overdueOutstandingMinor(string $currency): int
    {
        $documents = self::withPaidMinor(
            OwnerUiScope::apply(Doc::query(), includeGlobal: false)
                ->where('status', DocStatus::normalize(Overdue::class))
                ->where('currency', $currency)
                ->select(['id', 'total_minor']),
        );

        return (int) $documents->getModel()->getConnection()->query()
            ->fromSub($documents->toBase(), 'document_balances')
            ->selectRaw('COALESCE(SUM(CASE WHEN total_minor > COALESCE(paid_minor, 0) THEN total_minor - COALESCE(paid_minor, 0) ELSE 0 END), 0) as outstanding_minor')
            ->value('outstanding_minor');
    }

    /**
     * @param Builder<Doc> $documents
     * @return Builder<Doc>
     */
    public static function withPaidMinor(Builder $documents): Builder
    {
        $document = $documents->getModel();

        return $documents->withSum(['payments as paid_minor' => static function (Builder $payments) use ($document): void {
            $payments->withoutGlobalScope(OwnerScope::class)
                ->where('status', DocPaymentStatus::Paid->value)
                ->whereColumn($payments->qualifyColumn('currency'), $document->qualifyColumn('currency'));

            // Correlate the payment owner to its parent, including global rows.
            foreach (['owner_type', 'owner_id'] as $column) {
                $paymentColumn = $payments->qualifyColumn($column);
                $documentColumn = $document->qualifyColumn($column);

                $payments->where(static function (Builder $query) use ($paymentColumn, $documentColumn): void {
                    $query->whereColumn($paymentColumn, $documentColumn)
                        ->orWhere(static fn (Builder $global): Builder => $global
                            ->whereNull($paymentColumn)
                            ->whereNull($documentColumn));
                });
            }
        }], 'amount_minor');
    }
}
