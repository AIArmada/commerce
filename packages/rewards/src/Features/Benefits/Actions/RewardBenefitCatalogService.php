<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Actions;

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Data\RewardAwardSnapshot;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardFinancialReadinessAssessment;
use AIArmada\Rewards\Data\RewardVersionSnapshot;
use AIArmada\Rewards\Enums\RewardBenefitGrantStatus;
use AIArmada\Rewards\Enums\RewardBenefitItemStatus;
use AIArmada\Rewards\Enums\RewardBenefitStockKind;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Persistence\RewardBenefitStockLedger;
use AIArmada\Rewards\Support\RewardOperationKeys;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Catalog-backed benefit readiness and direct-entitlement fulfillment.
 *
 * coversProgram: every benefit_key configured on the program's current
 * version resolves to an active, unexpired catalog item with remaining
 * capacity. assess: per-award approval needs the same for the award's
 * frozen benefit_key; fulfillment additionally needs the direct grant at
 * a submittable gate. fulfill (invoked inside the award transition):
 * reserves one stock unit and issues the direct grant — no points move,
 * because direct entitlements are granted, not bought.
 */
final class RewardBenefitCatalogService implements RewardBenefitCatalog
{
    public function coversProgram(string $programId, ?RewardVersionSnapshot $version): bool
    {
        if (! $version instanceof RewardVersionSnapshot) {
            return false;
        }

        $keys = $this->configuredBenefitKeys($version->rules);

        if ($keys === []) {
            return false;
        }

        foreach ($keys as $key) {
            if (! $this->itemReady((string) $programId, $key)) {
                return false;
            }
        }

        return true;
    }

    public function assess(RewardAwardSnapshot $award, bool $fulfill): RewardFinancialReadinessAssessment
    {
        if ($award->component !== RewardComponent::Benefit->value) {
            return new RewardFinancialReadinessAssessment(ready: true);
        }

        $key = $award->amountSnapshot['benefit_key'] ?? null;

        if (! is_string($key) || $key === '') {
            return new RewardFinancialReadinessAssessment(
                ready: false,
                blockers: ['benefit-key-unreadable'],
            );
        }

        if ($fulfill) {
            $grant = RewardBenefitGrant::query()
                ->where('award_id', $award->id)
                ->first();

            if ($grant instanceof RewardBenefitGrant) {
                if (! in_array($grant->status, [RewardBenefitGrantStatus::Reserved, RewardBenefitGrantStatus::Issued], true)) {
                    return new RewardFinancialReadinessAssessment(
                        ready: false,
                        blockers: ['benefit-grant-not-issuable:' . $grant->status->value],
                    );
                }

                return new RewardFinancialReadinessAssessment(
                    ready: true,
                    notes: ['Direct grant issues inside the fulfillment transition.'],
                );
            }
        }

        if (! $this->itemReady((string) $award->programId, $key)) {
            return new RewardFinancialReadinessAssessment(
                ready: false,
                blockers: ['benefit-item-unavailable:' . $key],
                notes: ['The catalog item is missing, retired, expired, or out of stock.'],
            );
        }

        if (! $fulfill) {
            return new RewardFinancialReadinessAssessment(
                ready: true,
                notes: ['Catalog item is available for the frozen benefit key.'],
            );
        }

        return new RewardFinancialReadinessAssessment(
            ready: true,
            notes: ['Direct grant issues inside the fulfillment transition.'],
        );
    }

    public function fulfill(RewardAwardSnapshot $award, CarbonImmutable $decided): void
    {
        $key = $award->amountSnapshot['benefit_key'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('Refused: benefit award carries no frozen benefit key.');
        }

        $grantKey = 'award-grant:' . (string) $award->id;

        $existing = RewardBenefitGrant::query()->where('grant_key', $grantKey)->lockForUpdate()->first();

        if ($existing instanceof RewardBenefitGrant) {
            return;
        }

        $item = RewardBenefitItem::query()
            ->where('program_id', (string) $award->programId)
            ->where('benefit_key', $key)
            ->lockForUpdate()
            ->first();

        if (! $item instanceof RewardBenefitItem) {
            throw new InvalidArgumentException("Refused: benefit catalog item [{$key}] is missing.");
        }

        if (! $item->direct_entitlement) {
            throw new InvalidArgumentException("Refused: benefit item [{$key}] is point-funded, not a direct entitlement.");
        }

        if ($item->status !== RewardBenefitItemStatus::Active) {
            throw new InvalidArgumentException("Refused: benefit item [{$key}] is retired.");
        }

        if ($item->expires_at !== null && ! $item->expires_at->greaterThan($decided)) {
            throw new InvalidArgumentException("Refused: benefit item [{$key}] has expired.");
        }

        if (RewardBenefitStockLedger::lockedBalances($item)['available'] < 1) {
            throw new InvalidArgumentException("Refused: benefit item [{$key}] is out of stock.");
        }

        $grant = RewardBenefitGrant::query()->create([
            'grant_key' => $grantKey,
            'item_id' => $item->getKey(),
            'recipient_type' => (string) $award->recipientType,
            'recipient_id' => (string) $award->recipientId,
            'award_id' => $award->id,
            'reservation_key' => null,
            'quantity' => 1,
            'status' => RewardBenefitGrantStatus::Reserved,
            'fulfillment_adapter' => 'manual',
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_role' => 'system',
            'reserved_at' => $decided,
        ]);

        RewardBenefitStockLedger::append(
            RewardBenefitStockKind::Reserve,
            RewardOperationKeys::bounded("stock-reserve:{$grantKey}"),
            (string) $item->getKey(),
            1,
            (string) $grant->getKey(),
            'system',
            null,
            'system',
            $decided,
        );
    }

    /**
     * @param  array<string, mixed>|null  $rules
     * @return list<string>
     */
    private function configuredBenefitKeys(mixed $rules): array
    {
        if (! is_array($rules) || ! is_array($rules['components'] ?? null)) {
            return [];
        }

        $keys = [];

        foreach ($rules['components'] as $component) {
            if (! is_array($component) || ($component['type'] ?? null) !== RewardComponent::Benefit->value) {
                continue;
            }

            $configurations = is_array($component['variants'] ?? null) ? $component['variants'] : [$component];

            foreach ($configurations as $configuration) {
                if (is_array($configuration) && is_string($configuration['benefit_key'] ?? null)) {
                    $keys[] = $configuration['benefit_key'];
                }
            }
        }

        return array_values(array_unique($keys));
    }

    private function itemReady(string $programId, string $key): bool
    {
        $item = RewardBenefitItem::query()
            ->where('program_id', $programId)
            ->where('benefit_key', $key)
            ->where('status', RewardBenefitItemStatus::Active)
            ->orderByDesc('id')
            ->first();

        if (! $item instanceof RewardBenefitItem) {
            return false;
        }

        if (! $item->direct_entitlement) {
            return false;
        }

        if ($item->expires_at !== null && ! $item->expires_at->greaterThan(CarbonImmutable::now('UTC'))) {
            return false;
        }

        return RewardBenefitStockLedger::balances($item)['available'] >= 1;
    }
}
