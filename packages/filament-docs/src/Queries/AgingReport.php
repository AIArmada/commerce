<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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

        return OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->where('currency', $currency)
            ->whereIn('status', [
                DocStatus::normalize(Pending::class),
                DocStatus::normalize(Sent::class),
                DocStatus::normalize(PartiallyPaid::class),
                DocStatus::normalize(Overdue::class),
            ])
            ->whereNotNull('due_date')
            ->withSum(['payments as paid_minor' => static fn (Builder $query): Builder => $query
                ->forOwner(includeGlobal: false)
                ->where('status', DocPaymentStatus::Paid->value)
                ->where('currency', $currency)], 'amount_minor');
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
     * @param Builder<TModel> $query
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
        $summary = array_fill_keys(['current', '1-30', '31-60', '61-90', '90+'], ['count' => 0, 'amount_minor' => 0]);

        foreach (self::query()->cursor() as $doc) {
            $bucket = self::bucket(self::daysOverdue($doc, $today));
            $summary[$bucket]['count']++;
            $summary[$bucket]['amount_minor'] += self::outstanding($doc);
        }

        return $summary;
    }
}
