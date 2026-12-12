<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Persistence;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Ticketing\Contracts\PassTransferServiceInterface;
use AIArmada\Ticketing\Data\PassTransferData;
use AIArmada\Ticketing\Data\TransferInputData;
use AIArmada\Ticketing\Events\PassTransferred;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassHolderData;
use AIArmada\Ticketing\Support\HolderAttributesValidator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;

final readonly class PassTransferWriter implements PassTransferServiceInterface
{
    public function __construct(
        private MapPassData $mapPassData,
        private MapPassHolderData $mapPassHolderData,
    ) {}

    public function transfer(TransferInputData $input): string
    {
        return (new Pass)->getConnection()->transaction(function () use ($input): string {
            $pass = OwnerUiScope::apply(Pass::query(), includeGlobal: false)->whereKey($input->pass_id)->lockForUpdate()->first();

            if (! $pass instanceof Pass) {
                throw new AuthorizationException('The pass is not accessible in the current owner scope.');
            }

            if (! $this->isTransferable($pass)) {
                throw new RuntimeException('Pass cannot be transferred in its current state.');
            }

            $config = OwnerScopeConfigFactory::forModelClass($pass::class);

            if ($config->enabled && $pass->getAttribute($config->ownerTypeColumn) === null && $pass->getAttribute($config->ownerIdColumn) === null) {
                return OwnerContext::withOwner(null, fn (): string => $this->transferInput($pass, $input));
            }

            return $this->transferInput($pass, $input);
        });
    }

    private function transferInput(Pass $pass, TransferInputData $input): string
    {
        if ($input->existing_holder_id !== null) {
            $holder = PassHolder::query()->whereKey($input->existing_holder_id)->lockForUpdate()->first();

            if (! $holder instanceof PassHolder) {
                throw new AuthorizationException('The holder is not accessible in the current owner scope.');
            }
        } else {
            $holder = new PassHolder([
                'holder_type' => $input->holder_type,
                'holder_id' => $input->holder_id,
                'name' => $input->name,
                'email' => $input->email,
                'metadata' => $input->metadata,
            ]);
        }

        $this->assertHolderBelongsToPass($pass, $holder);
        HolderAttributesValidator::validateAttributes($holder->getAttributes());

        return (string) $this->transferLocked($pass, $holder, $input)->getKey();
    }

    /**
     * Execute the holder switch. The pass row must already be locked; the
     * lock serializes concurrent transfers of the same pass.
     */
    private function transferLocked(Pass $freshPass, PassHolder $newHolder, TransferInputData $input): PassHolder
    {
        $newHolder->pass_id = $freshPass->getKey();
        $newHolder->is_current = false;

        $config = OwnerScopeConfigFactory::forModelClass($freshPass::class);

        if (! $newHolder->exists && $config->enabled) {
            $holderConfig = OwnerScopeConfigFactory::forModelClass($newHolder::class);
            $newHolder->setAttribute($holderConfig->ownerTypeColumn, $freshPass->getAttribute($config->ownerTypeColumn));
            $newHolder->setAttribute($holderConfig->ownerIdColumn, $freshPass->getAttribute($config->ownerIdColumn));
        }

        $newHolder->save();

        $previousHolders = PassHolder::query()
            ->where('pass_id', $freshPass->getKey())
            ->whereKeyNot($newHolder->getKey())
            ->where('is_current', true)
            ->lockForUpdate()
            ->orderBy('created_at')
            ->get();

        $previousHolder = $previousHolders->first();
        $now = CarbonImmutable::now();

        foreach ($previousHolders as $holder) {
            $holder->is_current = false;
            $holder->transferred_at = $now;
            $holder->save();
        }

        $newHolder->is_current = true;
        $newHolder->transferred_at = null;
        $newHolder->save();

        $transfer = new PassTransfer;
        $transfer->pass_id = $freshPass->getKey();
        $transfer->from_holder_id = $previousHolder?->getKey();
        $transfer->to_holder_id = $newHolder->getKey();
        $transfer->reason = $input->reason;
        if ($config->enabled) {
            $transferConfig = OwnerScopeConfigFactory::forModelClass($transfer::class);
            $transfer->setAttribute($transferConfig->ownerTypeColumn, $freshPass->getAttribute($config->ownerTypeColumn));
            $transfer->setAttribute($transferConfig->ownerIdColumn, $freshPass->getAttribute($config->ownerIdColumn));
        }

        $transfer->save();

        $transferredAt = CarbonImmutable::now();
        $payload = new PassTransferData(
            pass: $this->mapPassData->handle($freshPass),
            previousHolder: $this->mapPassHolderData->handle($previousHolder ?? $newHolder),
            newHolder: $this->mapPassHolderData->handle($newHolder),
            reason: $input->reason,
            transferredAt: $transferredAt,
            bulk: $input->bulk,
        );

        $freshPass->getConnection()->afterCommit(fn () => event(new PassTransferred($payload)));

        return $newHolder;
    }

    public function canTransfer(string $passId): bool
    {
        $pass = OwnerUiScope::apply(Pass::query(), includeGlobal: false)->find($passId);

        return $pass instanceof Pass && $this->isTransferable($pass);
    }

    private function isTransferable(Pass $pass): bool
    {
        if (! $pass->isValid()) {
            return false;
        }

        if ($pass->transfer_expires_at !== null && CarbonImmutable::now()->greaterThanOrEqualTo($pass->transfer_expires_at)) {
            return false;
        }

        return true;
    }

    private function assertHolderBelongsToPass(Pass $pass, PassHolder $newHolder): void
    {
        if (! $newHolder->exists) {
            return;
        }

        if ($newHolder->getAttribute('pass_id') !== null && (string) $newHolder->getAttribute('pass_id') !== (string) $pass->getKey()) {
            throw new InvalidArgumentException('The holder already belongs to a different pass.');
        }

        $config = OwnerScopeConfigFactory::forModelClass($pass::class);
        $holderConfig = OwnerScopeConfigFactory::forModelClass($newHolder::class);

        if ($config->enabled
            && ($newHolder->getAttribute($holderConfig->ownerTypeColumn) !== $pass->getAttribute($config->ownerTypeColumn)
                || (string) $newHolder->getAttribute($holderConfig->ownerIdColumn) !== (string) $pass->getAttribute($config->ownerIdColumn))
        ) {
            throw new AuthorizationException('The holder is not accessible in the current owner scope.');
        }
    }
}
