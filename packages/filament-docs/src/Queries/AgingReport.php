<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

final readonly class AgingReport
{
    public static function currency(): string
    {
        return MoneyFormatter::normalizeCurrency((string) config('docs.defaults.currency', 'MYR'));
    }

    /** @return Builder<Doc> */
    public static function query(): Builder
    {
        $currency = self::currency();

        return DocumentPaymentTotals::withPaidMinor(OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->where('currency', $currency)
            ->whereIn('status', [
                DocStatus::normalize(Pending::class),
                DocStatus::normalize(Sent::class),
                DocStatus::normalize(PartiallyPaid::class),
                DocStatus::normalize(Overdue::class),
            ])
            ->whereNotNull('due_date'));
    }

    public static function outstanding(Doc $doc): int
    {
        return max(0, $doc->total_minor - (int) $doc->getAttribute('paid_minor'));
    }

    public static function daysOverdue(Doc $doc, CarbonImmutable $today): int
    {
        return $doc->due_date === null ? 0 : max(0, (int) $doc->due_date->startOfDay()->diffInDays($today));
    }

    public static function bucket(int $days): string
    {
        return match (true) {
            $days <= 0 => 'current',
            $days <= 30 => '1-30',
            $days <= 60 => '31-60',
            $days <= 90 => '61-90',
            default => '90+',
        };
    }

    /** @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function filterBucket(Builder $query, string $bucket, CarbonImmutable $today): Builder
    {
        return match ($bucket) {
            'current' => $query->where('due_date', '>=', $today->toDateString()),
            '1-30' => $query->whereBetween('due_date', [$today->subDays(30)->toDateString(), $today->subDay()->toDateString()]),
            '31-60' => $query->whereBetween('due_date', [$today->subDays(60)->toDateString(), $today->subDays(31)->toDateString()]),
            '61-90' => $query->whereBetween('due_date', [$today->subDays(90)->toDateString(), $today->subDays(61)->toDateString()]),
            '90+' => $query->where('due_date', '<', $today->subDays(90)->toDateString()),
            default => $query,
        };
    }

    /** @return array<string, array{count: int, amount_minor: int}> */
    public function summary(): array
    {
        $today = CarbonImmutable::today();
        $outstanding = 'CASE WHEN total_minor > COALESCE(paid_minor, 0) THEN total_minor - COALESCE(paid_minor, 0) ELSE 0 END';

        $buckets = [
            'current' => ['from' => $today->toDateString(), 'before' => null],
            '1-30' => ['from' => $today->subDays(30)->toDateString(), 'before' => $today->toDateString()],
            '31-60' => ['from' => $today->subDays(60)->toDateString(), 'before' => $today->subDays(30)->toDateString()],
            '61-90' => ['from' => $today->subDays(90)->toDateString(), 'before' => $today->subDays(60)->toDateString()],
            '90+' => ['from' => null, 'before' => $today->subDays(90)->toDateString()],
        ];

        $selects = [];
        $bindings = [];

        foreach ($buckets as $bucket => $range) {
            $condition = match ($bucket) {
                'current' => 'due_date >= ?',
                '90+' => 'due_date < ?',
                default => 'due_date >= ? AND due_date < ?',
            };
            $alias = 'bucket_' . preg_replace('/[^a-z0-9]+/', '_', $bucket);

            $selects[] = "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) as {$alias}_count";
            $selects[] = "COALESCE(SUM(CASE WHEN {$condition} THEN {$outstanding} ELSE 0 END), 0) as {$alias}_amount";

            $rangeBindings = [];

            if ($range['from'] !== null) {
                $rangeBindings[] = $range['from'];
            }

            if ($range['before'] !== null) {
                $rangeBindings[] = $range['before'];
            }

            $bindings = [...$bindings, ...$rangeBindings, ...$rangeBindings];
        }

        $row = DB::query()
            ->fromSub(self::query()->toBase(), 'documents')
            ->addSelect(new Expression(implode(', ', $selects)))
            ->addBinding($bindings, 'select')
            ->first();

        $summary = [];

        foreach (array_keys($buckets) as $bucket) {
            $alias = 'bucket_' . preg_replace('/[^a-z0-9]+/', '_', $bucket);

            $summary[$bucket] = [
                'count' => (int) ($row->{$alias . '_count'} ?? 0),
                'amount_minor' => (int) ($row->{$alias . '_amount'} ?? 0),
            ];
        }

        return $summary;
    }
}
