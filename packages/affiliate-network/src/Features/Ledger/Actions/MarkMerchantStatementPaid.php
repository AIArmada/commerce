<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class MarkMerchantStatementPaid
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly Fulfillment $fulfillment,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
    ) {}

    public function execute(string $statementId, string $paymentReference): MerchantStatement
    {
        $paymentReference = mb_trim($paymentReference);

        if ($paymentReference === '' || mb_strlen($paymentReference) > 255) {
            throw new InvalidArgumentException('A nonempty payment reference of at most 255 characters is required.');
        }

        $connection = (new MerchantStatement)->getConnection();

        if ($connection !== (new NetworkConversionLeg)->getConnection()) {
            throw new LogicException('Merchant statement operations require a shared database connection.');
        }

        $statement = $connection->transaction(function () use ($statementId, $paymentReference): MerchantStatement {
            $statement = MerchantStatement::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId, lockForUpdate: true)
                : MerchantStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();

            if ($statement->status === SettlementStatus::Paid) {
                if ($statement->payment_reference !== $paymentReference) {
                    throw new InvalidArgumentException('Payment reference conflicts with the recorded settlement.');
                }

                return $statement;
            }

            if ($statement->status !== SettlementStatus::Issued) {
                throw new InvalidArgumentException('Only issued statements can be marked paid.');
            }

            $statement->forceFill([
                'status' => SettlementStatus::Paid,
                'paid_at' => CarbonImmutable::now(),
                'payment_reference' => $paymentReference,
            ])->save();

            return $statement;
        });

        $this->fulfillAttachedLegs($statement);

        return $statement->refresh();
    }

    private function fulfillAttachedLegs(MerchantStatement $statement): void
    {
        $site = $this->sites->findByIdUnscoped((string) $statement->site_id);

        if ($site === null || ! $site->requireSettledForPayout || ! $this->fulfillment->fulfillsAutomatically()) {
            return;
        }

        $ids = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('statement_id', $statement->getKey())
            ->where('site_id', $statement->site_id)
            ->where('status', LegStatus::Posted)
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->whereNull('fulfilled_at')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        foreach ($ids as $id) {
            $this->fulfillConversionLeg->execute($id);
        }
    }
}
