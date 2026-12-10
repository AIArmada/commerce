<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Support;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use Illuminate\Database\Eloquent\Model;

final class WebhookOwnerBatchRunner
{
    private const WEBHOOK_NAME = 'chip.webhook';

    /**
     * @param  callable(?Model, ?int=): array{processed: int, succeeded: int, failed: int}  $callback
     * @return array{processed: int, succeeded: int, failed: int}
     */
    public function run(callable $callback, int $limit = 0): array
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return $callback(null);
        }

        $owner = OwnerContext::resolve();

        if ($owner !== null) {
            return $callback($owner);
        }

        $owners = OwnerContext::withOwner(null, fn (): array => app(ReadWebhookCalls::class)->distinctOwnerTuples(self::WEBHOOK_NAME));

        if ($owners === []) {
            return OwnerContext::withOwner(null, fn (): array => $callback(null));
        }

        $totals = [
            'processed' => 0,
            'succeeded' => 0,
            'failed' => 0,
        ];

        foreach ($owners as $tuple) {
            if ($limit > 0 && $totals['processed'] >= $limit) {
                break;
            }

            $remainingLimit = $limit > 0 ? (int) ($limit - $totals['processed']) : 0;
            $owner = OwnerTupleParser::fromTypeAndId($tuple->ownerType, $tuple->ownerId)->toOwnerModel();

            $result = OwnerContext::withOwner($owner, fn () => $callback($owner, $remainingLimit > 0 ? $remainingLimit : null));

            $totals['processed'] += $result['processed'];
            $totals['succeeded'] += $result['succeeded'];
            $totals['failed'] += $result['failed'];
        }

        return $totals;
    }
}
