<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Features\Lifecycle\Models\DocStatusHistory;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Cancelled;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Refunded;
use AIArmada\Docs\States\Sent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

final readonly class ManageDocuments implements DocumentLifecycle
{
    public function changeStatus(string $docId, string $status, ?string $notes = null): bool
    {
        return (new Doc)->getConnection()->transaction(function () use ($docId, $status, $notes): bool {
            $doc = $this->lockDocument($docId);
            $target = DocStatus::resolveStateClassFor($status, $doc);

            if ($doc->status->equals($target)) {
                return false;
            }

            return $this->withDocumentOwner($doc, function () use ($doc, $target, $notes): bool {
                $this->transition($doc, $target, $notes);

                return $doc->status->equals($target);
            });
        });
    }

    public function markPaid(string $docId, ?string $notes = null): bool
    {
        return $this->transitionWhen($docId, Paid::class, $notes, static fn (Doc $doc): bool => $doc->canBePaid());
    }

    public function cancel(string $docId, ?string $notes = null): bool
    {
        return $this->transitionWhen($docId, Cancelled::class, $notes, static fn (Doc $doc): bool => ! $doc->status->equals(Paid::class) && ! $doc->status->equals(Refunded::class) && ! $doc->status->equals(Cancelled::class));
    }

    public function detectOverdue(string $docId): bool
    {
        return $this->transitionWhen($docId, Overdue::class, 'Automatic overdue detection', static fn (Doc $doc): bool => $doc->isOverdue() && ! $doc->status->equals(Overdue::class));
    }

    /** @param class-string<DocStatus> $target */
    private function transitionWhen(string $docId, string $target, ?string $notes, callable $eligible): bool
    {
        return (new Doc)->getConnection()->transaction(function () use ($docId, $target, $notes, $eligible): bool {
            $doc = $this->lockDocument($docId);

            if (! $eligible($doc)) {
                return false;
            }

            $this->withDocumentOwner($doc, fn () => $this->transition($doc, $target, $notes));

            return true;
        });
    }

    public function delete(array $docIds): void
    {
        $docIds = array_values(array_unique($docIds));
        sort($docIds, SORT_STRING);

        (new Doc)->getConnection()->transaction(function () use ($docIds): void {
            foreach ($this->lockDocuments($docIds) as $doc) {
                $this->withDocumentOwner($doc, function () use ($doc): void {
                    if ($doc->hasFinancialEvidence()) {
                        throw new LogicException('Documents with payment or e-invoice evidence cannot be deleted.');
                    }

                    if ($doc->delete() !== true) {
                        throw new LogicException('Document deletion was rejected.');
                    }
                });
            }
        });
    }

    public function markSent(array $docIds, ?string $notes = null): array
    {
        $docIds = array_values(array_unique($docIds));
        sort($docIds, SORT_STRING);

        return (new Doc)->getConnection()->transaction(function () use ($docIds, $notes): array {
            $marked = 0;
            $skipped = 0;

            foreach ($this->lockDocuments($docIds) as $doc) {
                if (! $doc->status->equals(Draft::class) && ! $doc->status->equals(Pending::class)) {
                    $skipped++;

                    continue;
                }

                $this->withDocumentOwner($doc, fn () => $this->transition($doc, Sent::class, $notes));
                $marked++;
            }

            return ['marked' => $marked, 'skipped' => $skipped];
        });
    }

    /** @param class-string<DocStatus> $target */
    private function transition(Doc $doc, string $target, ?string $notes): void
    {
        $oldStatus = $doc->status;
        $timestamp = match ($target) {
            Sent::class => 'sent_at',
            Paid::class => 'paid_at',
            Cancelled::class => 'cancelled_at',
            Overdue::class => 'overdue_at',
            Refunded::class => 'refunded_at',
            default => null,
        };

        if ($timestamp !== null && $doc->{$timestamp} === null) {
            $doc->{$timestamp} = CarbonImmutable::now();
        }

        $doc->status->transitionTo($target);

        DocStatusHistory::query()->create([
            'doc_id' => $doc->getKey(),
            'status' => $target,
            'notes' => $notes ?? "Status changed from {$oldStatus->label()} to " . DocStatus::labelFor($target, $doc),
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    private function lockDocument(string $docId): Doc
    {
        $doc = Doc::query()->forOwner()->lockForUpdate()->find($docId);

        if ($doc instanceof Doc) {
            return $doc;
        }

        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId);
        }

        throw (new ModelNotFoundException)->setModel(Doc::class, [$docId]);
    }

    /**
     * @param  list<string>  $docIds
     * @return list<Doc>
     */
    private function lockDocuments(array $docIds): array
    {
        if ($docIds === []) {
            return [];
        }

        $docs = Doc::query()
            ->forOwner()
            ->whereKey($docIds)
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Doc $doc): string => (string) $doc->getKey());

        $locked = [];

        foreach ($docIds as $docId) {
            $doc = $docs->get($docId);

            if (! $doc instanceof Doc) {
                if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
                    OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId);
                }

                throw (new ModelNotFoundException)->setModel(Doc::class, [$docId]);
            }

            $locked[] = $doc;
        }

        return $locked;
    }

    private function withDocumentOwner(Doc $doc, callable $callback): mixed
    {
        if (! OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            return $callback();
        }

        $current = OwnerContext::resolve();

        if ($current !== null && $doc->belongsToOwner($current)) {
            return $callback();
        }

        if (! $doc->hasOwner() && OwnerContext::isExplicitGlobal()) {
            return $callback();
        }

        return OwnerContext::withOwner(
            OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id),
            $callback,
        );
    }
}
