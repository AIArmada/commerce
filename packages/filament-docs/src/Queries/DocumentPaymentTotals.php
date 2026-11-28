<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Queries;

use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Models\Doc;
use Illuminate\Database\Eloquent\Builder;

final readonly class DocumentPaymentTotals
{
    /**
     * @param Builder<Doc> $documents
     * @return Builder<Doc>
     */
    public static function withPaidMinor(Builder $documents): Builder
    {
        $document = $documents->getModel();

        return $documents->withSum(['payments as paid_minor' => static function (Builder $payments) use ($document): void {
            $payments->withoutOwnerScope()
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
