<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Support\HolderAttributesValidator;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class IssuePassesAction
{
    public function __construct(private PassIssuerInterface $issuer) {}

    /** @return Collection<int, Pass> */
    public function handle(PassIssuanceContext $context): Collection
    {
        $connection = (new Pass)->getConnection();

        return $connection->transaction(function () use ($context, $connection): Collection {
            $ids = $this->issuer->issuePassesFor($context);
            $byId = Pass::query()->whereKey($ids)->where('ticket_type_id', $context->ticketTypeId)->get()->keyBy('id');

            if (count($ids) !== count(array_unique($ids)) || $byId->count() !== count($ids) || count($ids) !== max(0, $context->quantity)) {
                throw new RuntimeException('Pass issuer returned an invalid issuance batch.');
            }

            $passes = new Collection(array_map(static fn (string $id): Pass => $byId->get($id) ?? throw new RuntimeException('Issued pass no longer exists.'), $ids));

            foreach ($passes->values() as $index => $pass) {
                $holderAttributes = $this->resolveHolderAttributesForPass($context->holderAttributes, $index);

                if ($holderAttributes !== []) {
                    $this->createHolder($pass, $holderAttributes);
                }
            }

            $passIds = array_values(array_map(static fn (Pass $pass): string => (string) $pass->getKey(), $passes->all()));

            if ($passIds !== []) {
                $connection->afterCommit(static function () use ($passIds): void {
                    app(PassDeliveryServiceInterface::class)->deliverMany($passIds);
                });
            }

            return $passes;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>|array<string, mixed>  $holderAttributes
     * @return array<string, mixed>
     */
    private function resolveHolderAttributesForPass(array $holderAttributes, int $index): array
    {
        if ($holderAttributes === []) {
            return [];
        }

        if (array_is_list($holderAttributes)) {
            $attributes = $holderAttributes[$index] ?? null;

            return is_array($attributes) ? $attributes : [];
        }

        $attributes = [];

        foreach ($holderAttributes as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Holder attribute names must be strings.');
            }

            $attributes[$key] = $value;
        }

        return $attributes;
    }

    /** @param array<string, mixed> $holderAttributes */
    private function createHolder(Pass $pass, array $holderAttributes): PassHolder
    {
        HolderAttributesValidator::validateAttributes($holderAttributes);

        $holder = new PassHolder;
        $holder->setConnection($pass->getConnectionName());
        $holder->pass_id = $pass->getKey();
        $holder->name = $holderAttributes['name'] ?? null;
        $holder->email = $holderAttributes['email'] ?? null;

        if (isset($holderAttributes['holder_type'], $holderAttributes['holder_id'])) {
            $holder->holder_type = $holderAttributes['holder_type'];
            $holder->holder_id = $holderAttributes['holder_id'];
        }

        $passConfig = OwnerScopeConfigFactory::forModelClass($pass::class);
        $holderConfig = OwnerScopeConfigFactory::forModelClass($holder::class);
        $holder->setAttribute($holderConfig->ownerTypeColumn, $pass->getAttribute($passConfig->ownerTypeColumn));
        $ownerId = $pass->getAttribute($passConfig->ownerIdColumn);
        $holder->setAttribute($holderConfig->ownerIdColumn, $ownerId === null ? null : (string) $ownerId);
        $holder->is_current = true;
        $holder->save();

        return $holder;
    }
}
