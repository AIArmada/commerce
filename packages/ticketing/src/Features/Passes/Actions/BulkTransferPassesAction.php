<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Ticketing\Data\PassTransferData;
use AIArmada\Ticketing\Exceptions\BulkTransferSizeExceededException;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Jobs\BulkSendTransferNotificationsJob;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassHolderData;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final readonly class BulkTransferPassesAction
{
    public function __construct(
        private TransferPassToHolderAction $transfer,
        private MapPassData $mapPassData,
        private MapPassHolderData $mapPassHolderData,
    ) {}

    /**
     * @param  array<int, string>  $passIds
     * @param  array<string, mixed>  $holderAttributes
     */
    public function handle(
        array $passIds,
        PassHolder | Model | null $newHolder,
        ?string $reason = null,
        array $holderAttributes = [],
        ?Model $authorizedBy = null,
    ): Collection {
        $maxSize = (int) config('ticketing.transfers.bulk_max_size', 100);

        if ($passIds === []) {
            throw new InvalidArgumentException('At least one pass ID is required for bulk transfer.');
        }

        if (count($passIds) > $maxSize) {
            throw new BulkTransferSizeExceededException($maxSize, count($passIds));
        }

        $requestedPassIds = array_values(array_unique($passIds));

        return (new Pass)->getConnection()->transaction(function () use ($requestedPassIds, $newHolder, $reason, $holderAttributes, $authorizedBy): Collection {
            /** @var Collection<int, Pass> $passes */
            $passes = OwnerUiScope::apply(Pass::query(), includeGlobal: false)->whereIn('id', $requestedPassIds)->orderBy('id')->lockForUpdate()->get();
            $missingPassIds = array_values(array_diff($requestedPassIds, $passes->modelKeys()));

            if ($missingPassIds !== []) {
                throw (new ModelNotFoundException)->setModel(Pass::class, $missingPassIds);
            }

            $this->assertSingleOwner($passes);

            $previousHolders = PassHolder::query()
                ->whereIn('pass_id', $passes->modelKeys())
                ->where('is_current', true)
                ->get();

            $previousByPass = $previousHolders->keyBy(fn (PassHolder $holder): string => (string) $holder->pass_id);
            $newHolders = new Collection;
            $transfers = [];
            $now = CarbonImmutable::now();

            foreach ($passes as $pass) {
                $newHolderModel = $this->transfer->handle(
                    $pass,
                    $this->holderForPass($newHolder, $pass),
                    $holderAttributes,
                    $reason,
                    $authorizedBy,
                    bulk: true,
                );

                $newHolders->push($newHolderModel);
                $previousHolder = $previousByPass->get((string) $pass->getKey());

                $transfers[] = new PassTransferData(
                    pass: $this->mapPassData->handle($pass),
                    previousHolder: $this->mapPassHolderData->handle($previousHolder instanceof PassHolder ? $previousHolder : $newHolderModel),
                    newHolder: $this->mapPassHolderData->handle($newHolderModel),
                    reason: $reason,
                    transferredAt: $now,
                    bulk: true,
                );
            }

            $firstPass = $passes->first();
            $ownerConfig = $firstPass instanceof Pass
                ? OwnerScopeConfigFactory::forModelClass($firstPass::class)
                : Pass::ownerScopeConfig();
            $ownerType = $firstPass?->getAttribute($ownerConfig->ownerTypeColumn);
            $ownerId = $firstPass?->getAttribute($ownerConfig->ownerIdColumn);

            dispatch(new BulkSendTransferNotificationsJob(
                transfers: $transfers,
                ownerType: $ownerType,
                ownerId: $ownerId,
                ownerIsGlobal: $ownerType === null && $ownerId === null,
            ))->afterCommit();

            return $newHolders;
        });
    }

    /**
     * Each pass needs its own holder row: replicate a PassHolder template so
     * sequential transfers never re-point (steal) a single persisted row.
     */
    private function holderForPass(PassHolder | Model | null $newHolder, Pass $pass): PassHolder | Model | null
    {
        if (! $newHolder instanceof PassHolder) {
            return $newHolder;
        }

        if ($newHolder->exists
            && $newHolder->getAttribute('pass_id') !== null
            && (string) $newHolder->getAttribute('pass_id') !== (string) $pass->getKey()) {
            throw new InvalidArgumentException('The holder already belongs to a different pass.');
        }

        if ($newHolder->exists && (string) $newHolder->getAttribute('pass_id') === (string) $pass->getKey()) {
            return $newHolder;
        }

        return $newHolder->replicate(['pass_id']);
    }

    /** @param Collection<int, Pass> $passes */
    private function assertSingleOwner(Collection $passes): void
    {
        $firstPass = $passes->first();
        $ownerConfig = $firstPass instanceof Pass
            ? OwnerScopeConfigFactory::forModelClass($firstPass::class)
            : Pass::ownerScopeConfig();
        $ownerTuples = $passes
            ->map(fn (Pass $pass): string => ($pass->getAttribute($ownerConfig->ownerTypeColumn) ?? '') . '|' . ($pass->getAttribute($ownerConfig->ownerIdColumn) ?? ''))
            ->unique();

        if ($ownerTuples->count() > 1) {
            throw new AuthorizationException('Bulk transfer requires passes of a single owner.');
        }
    }
}
