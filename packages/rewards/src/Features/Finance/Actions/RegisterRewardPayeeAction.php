<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use AIArmada\Rewards\Enums\RewardPayeeStatus;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardPayoutTerms;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Member payee registration: the recipient submits a payout destination
 * for staff verification. Only methods the bound catalog serves can be
 * registered; an unconfigured method is refused instead of stranding an
 * unpayable row. The row lands Pending and never activates itself; any
 * prior Pending registration for the same recipient + method is
 * superseded, while a live Verified destination stays in force until
 * staff verify the replacement.
 */
final readonly class RegisterRewardPayeeAction
{
    public function __construct(
        private RewardPayoutMethodCatalog $payoutMethods,
    ) {}

    use AsAction;

    public function handle(
        string $recipientType,
        string $recipientId,
        string $method,
        string $accountRef,
        string $accountDisplay,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?CarbonInterface $decidedAt = null,
    ): RewardPayee {
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        $recipientType = mb_trim($recipientType);
        $recipientId = mb_trim($recipientId);
        $method = mb_trim($method);
        $accountRef = mb_trim($accountRef);
        $accountDisplay = mb_trim($accountDisplay);

        if ($recipientType === '' || $recipientId === '') {
            throw new InvalidArgumentException('Recipient type and id must be non-empty.');
        }

        if ($actorType !== 'user' || $actorId !== $recipientId) {
            throw new InvalidArgumentException('Payee registration is only for the recipient themselves.');
        }

        if ($method === '' || mb_strlen($method) > 32) {
            throw new InvalidArgumentException('Payee method must be 1..32 characters.');
        }

        if ($accountRef === '' || mb_strlen($accountRef) > 191) {
            throw new InvalidArgumentException('Payee account ref must be 1..191 characters.');
        }

        if ($accountDisplay === '' || mb_strlen($accountDisplay) > 191) {
            throw new InvalidArgumentException('Payee account display must be 1..191 characters.');
        }

        $catalog = $this->payoutMethods;

        if (! $catalog->isRegistered($method)) {
            throw new InvalidArgumentException("Payout method [{$method}] is not configured.");
        }

        RewardPayoutTerms::assertValidDestination(
            $method,
            RewardPayoutTerms::detailsFor($method, $accountRef)
        );

        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        return (new RewardPayee)->getConnection()->transaction(function () use (
            $recipientType,
            $recipientId,
            $method,
            $accountRef,
            $accountDisplay,
            $decided,
        ): RewardPayee {
            $pending = OwnerScopeOverride::withoutIncludeGlobal(fn () => RewardPayee::query()
                ->where('recipient_type', $recipientType)
                ->where('recipient_id', $recipientId)
                ->where('method', $method)
                ->where('status', RewardPayeeStatus::Pending->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get());

            foreach ($pending as $row) {
                if (! $row->forceFill([
                    'status' => RewardPayeeStatus::Superseded,
                    'superseded_at' => $decided,
                ])->save()) {
                    throw new RuntimeException('Payee supersession was cancelled.');
                }
            }

            $payee = new RewardPayee([
                'recipient_type' => $recipientType,
                'recipient_id' => $recipientId,
                'method' => $method,
                'account_ref' => $accountRef,
                'account_display' => $accountDisplay,
                'status' => RewardPayeeStatus::Pending,
            ]);

            if (! $payee->save()) {
                throw new RuntimeException('Payee registration was cancelled.');
            }

            return $payee;
        });
    }
}
