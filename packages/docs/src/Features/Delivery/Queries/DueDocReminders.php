<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\CommerceSupport\Support\OwnerTuple\ParsedOwnerTuple;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Owns due-document queries and owner batching for reminder delivery.
 */
final class DueDocReminders
{
    /**
     * @return EloquentCollection<int, Doc>
     */
    public function dueSoon(int $daysBeforeDue, int $limit = 500, ?bool $includeGlobal = null): EloquentCollection
    {
        return $this->dueSoonQuery($daysBeforeDue, $includeGlobal)
            ->orderBy('due_date')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /** @return Builder<Doc> */
    public function dueSoonQuery(int $daysBeforeDue, ?bool $includeGlobal = null): Builder
    {
        $today = CarbonImmutable::today();
        $endExclusive = $today->addDays($daysBeforeDue)->addDay();

        return $this->forCurrentOwner($includeGlobal)
            ->whereIn('status', [Sent::value(), Pending::value()])
            ->whereNotNull('due_date')
            ->where('due_date', '>=', $today->toDateString())
            ->where('due_date', '<', $endExclusive->toDateString())
            ->whereDoesntHave('emails', function (Builder $query): void {
                $query->where('metadata->reminder_type', 'due_soon');
            })
            ->whereJsonContainsKey('customer_data->email');
    }

    /**
     * @return EloquentCollection<int, Doc>
     */
    public function overdue(int $daysAfterOverdue, int $limit = 500, ?bool $includeGlobal = null): EloquentCollection
    {
        return $this->overdueQuery($daysAfterOverdue, $includeGlobal)
            ->orderBy('due_date')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /** @return Builder<Doc> */
    public function overdueQuery(int $daysAfterOverdue, ?bool $includeGlobal = null): Builder
    {
        $endExclusive = CarbonImmutable::today()->subDays($daysAfterOverdue)->addDay();

        return $this->forCurrentOwner($includeGlobal)
            ->where('status', Overdue::value())
            ->whereNotNull('due_date')
            ->where('due_date', '<', $endExclusive->toDateString())
            ->whereDoesntHave('emails', function (Builder $query): void {
                $query->where('metadata->reminder_type', 'overdue');
            })
            ->whereJsonContainsKey('customer_data->email');
    }

    /**
     * Traverse a changing eligibility set without offset pagination. Failed
     * candidates must not prevent later documents from being considered.
     *
     * @param  Builder<Doc>  $query
     * @return Generator<int, Doc>
     */
    public function scheduledCandidates(Builder $query): Generator
    {
        $lastDate = null;
        $lastId = null;
        $hasCursor = false;

        do {
            $page = clone $query;

            if ($hasCursor) {
                $page->where(function (Builder $next) use ($lastDate, $lastId): void {
                    $next->where('due_date', '>', $lastDate)
                        ->orWhere(function (Builder $sameDate) use ($lastDate, $lastId): void {
                            $sameDate->where('due_date', $lastDate)->where('id', '>', $lastId);
                        });
                });
            }

            $docs = $page->orderBy('due_date')->orderBy('id')->limit(500)->get();

            foreach ($docs as $doc) {
                $lastDate = $doc->getRawOriginal('due_date');
                $lastId = (string) $doc->getKey();
                $hasCursor = true;

                yield $doc;
            }
        } while ($docs->count() === 500);
    }

    /**
     * @return Builder<Doc>
     */
    public function forCurrentOwner(?bool $includeGlobal = null): Builder
    {
        $query = Doc::query();

        if (! OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            return $query;
        }

        return $query->forOwner(
            OwnerContext::resolve(),
            $includeGlobal ?? OwnerScopeConfigFactory::fromConfig('docs.owner')->includeGlobal,
        );
    }

    /**
     * Enumerate the owner tuples that have documents eligible for reminder fan-out.
     *
     * @return Collection<int, ParsedOwnerTuple>
     */
    public function ownerTuples(?int $daysBeforeDue = null, ?int $daysAfterOverdue = null): Collection
    {
        $columns = OwnerTupleColumns::forModelClass(Doc::class);
        $today = CarbonImmutable::today();

        $query = Doc::query()
            ->withoutOwnerScope()
            ->select([$columns->ownerTypeColumn, $columns->ownerIdColumn])
            ->whereNotNull('due_date')
            ->whereJsonContainsKey('customer_data->email');

        if ($daysBeforeDue !== null || $daysAfterOverdue !== null) {
            $dueSoonEnd = $today->addDays($daysBeforeDue ?? 0)->addDay();
            $overdueEnd = $today->subDays($daysAfterOverdue ?? 0)->addDay();

            $query->where(function (Builder $query) use ($today, $dueSoonEnd, $overdueEnd): void {
                $query->where(function (Builder $dueSoon) use ($today, $dueSoonEnd): void {
                    $dueSoon->whereIn('status', [Sent::value(), Pending::value()])
                        ->where('due_date', '>=', $today->toDateString())
                        ->where('due_date', '<', $dueSoonEnd->toDateString());
                })->orWhere(function (Builder $overdue) use ($overdueEnd): void {
                    $overdue->where('status', Overdue::value())
                        ->where('due_date', '<', $overdueEnd->toDateString());
                });
            });
        } else {
            $query->whereIn('status', [Sent::value(), Pending::value(), Overdue::value()]);
        }

        return $query
            ->distinct()
            ->get()
            ->map(static fn (object $row): ParsedOwnerTuple => OwnerTupleParser::fromRow($row, $columns));
    }
}
