<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Support;

use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class WebhookOwnerBatchRunner
{
    /**
     * @param  callable(?Model, ?int=): array{processed: int, succeeded: int, failed: int}  $callback
     * @param  (Closure(Builder<Webhook>): mixed)|null  $constrainQuery
     * @return array{processed: int, succeeded: int, failed: int}
     */
    public function run(callable $callback, int $limit = 0, ?Closure $constrainQuery = null): array
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return $callback(null);
        }

        $owner = OwnerContext::resolve();

        if ($owner !== null) {
            return $callback($owner);
        }

        $query = Webhook::query()
            ->withoutGlobalScope('chip_webhook_calls')
            ->where('name', Webhook::WEBHOOK_NAME)
            ->withoutOwnerScope()
            ->select(['owner_type', 'owner_id'])
            ->distinct()
            ->orderBy('owner_type')
            ->orderBy('owner_id');

        if ($constrainQuery !== null) {
            $constrainQuery($query);
        }

        $totals = [
            'processed' => 0,
            'succeeded' => 0,
            'failed' => 0,
        ];
        $hasOwners = false;

        foreach ($query->cursor() as $row) {
            $hasOwners = true;

            if ($limit > 0 && $totals['processed'] >= $limit) {
                break;
            }

            $remainingLimit = $limit > 0 ? (int) ($limit - $totals['processed']) : 0;
            $owner = OwnerTupleParser::fromRow($row, OwnerTupleColumns::forModelClass(Webhook::class))->toOwnerModel();

            $result = OwnerContext::withOwner($owner, fn () => $callback($owner, $remainingLimit > 0 ? $remainingLimit : null));

            $totals['processed'] += $result['processed'];
            $totals['succeeded'] += $result['succeeded'];
            $totals['failed'] += $result['failed'];
        }

        if (! $hasOwners) {
            return OwnerContext::withOwner(null, fn (): array => $callback(null));
        }

        return $totals;
    }
}
