<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Contracts\AddressWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

final readonly class SavePrimaryAddressAction
{
    public function __construct(
        private AddressWriter $addresses,
        private AddressAttachmentWriter $attachments,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|null>|null  $areaAssignments
     * @param  array<string, mixed>  $assignmentMetadata
     */
    public function save(
        string $subjectType,
        string $subjectId,
        ?string $expectedAddressId,
        array $data,
        ?array $areaAssignments,
        array $assignmentMetadata = [],
        ?string $existingType = null,
    ): string {
        return OwnerScopeOverride::withoutIncludeGlobal(fn (): string => $this->connection($subjectType)->transaction(function () use ($subjectType, $subjectId, $expectedAddressId, $data, $areaAssignments, $assignmentMetadata, $existingType): string {
            AddressOwnerGuard::lockAddressableForWrite($subjectType, $subjectId);

            if ($expectedAddressId === null) {
                if ($this->primaryAttachments($subjectType, $subjectId, $existingType)->exists()) {
                    throw ValidationException::withMessages(['address' => 'The primary address changed before it could be saved.']);
                }

                $addressId = $this->addresses->execute($data, $areaAssignments, assignmentMetadata: $assignmentMetadata);
                $this->attachments->attach($addressId, $subjectType, $subjectId, $existingType ?? 'primary', true);

                return $addressId;
            }

            $address = AddressOwnerGuard::lockAddressForWrite($expectedAddressId);
            $pivot = $this->primaryAttachment($subjectType, $subjectId, $expectedAddressId, $existingType);

            if ($this->otherAttachments($address, $pivot)->exists()) {
                throw ValidationException::withMessages(['address' => 'A shared address cannot be edited.']);
            }

            return $this->addresses->execute($data, $areaAssignments, $expectedAddressId, $address::class, $assignmentMetadata);
        }));
    }

    public function clear(string $subjectType, string $subjectId, string $expectedAddressId, ?string $existingType = null): void
    {
        OwnerScopeOverride::withoutIncludeGlobal(function () use ($subjectType, $subjectId, $expectedAddressId, $existingType): void {
            $this->connection($subjectType)->transaction(function () use ($subjectType, $subjectId, $expectedAddressId, $existingType): void {
                AddressOwnerGuard::lockAddressableForWrite($subjectType, $subjectId);
                $address = AddressOwnerGuard::lockAddressForWrite($expectedAddressId);
                $pivot = $this->primaryAttachment($subjectType, $subjectId, $expectedAddressId, $existingType);
                $shared = $this->otherAttachments($address, $pivot)->exists();

                $this->attachments->detach($pivot->id);

                if (! $shared && $address->delete() !== true) {
                    throw new RuntimeException('The primary address could not be deleted.');
                }
            });
        });
    }

    private function connection(string $subjectType): ConnectionInterface
    {
        $subjectClass = Relation::getMorphedModel($subjectType) ?? $subjectType;

        if (! is_a($subjectClass, Model::class, true)) {
            throw new LogicException('A persisted addressable model type is required.');
        }

        $subject = new $subjectClass;
        $address = new (ModelResolver::addressClass());
        $pivot = new (ModelResolver::addressableClass());
        $connection = $address->getConnection();

        if ($subject->getMorphClass() !== $subjectType || $subject->getConnection() !== $connection || $pivot->getConnection() !== $connection) {
            throw new LogicException('Primary addresses require a canonical subject type and one shared database connection.');
        }

        return $connection;
    }

    private function primaryAttachment(string $subjectType, string $subjectId, string $addressId, ?string $type): Addressable
    {
        return $this->primaryAttachments($subjectType, $subjectId, $type)
            ->where('address_id', $addressId)
            ->lockForUpdate()
            ->sole();
    }

    /** @return Builder<Addressable> */
    private function primaryAttachments(string $subjectType, string $subjectId, ?string $type): Builder
    {
        return ModelResolver::addressableClass()::query()
            ->forOwner()
            ->where('addressable_type', $subjectType)
            ->where('addressable_id', $subjectId)
            ->when($type !== null, static fn (Builder $query) => $query->where('type', $type))
            ->where('is_primary', true)
            ->validNow();
    }

    /** @return Builder<Addressable> */
    private function otherAttachments(Address $address, Addressable $pivot): Builder
    {
        return (new (ModelResolver::addressableClass()))->newQueryWithoutScopes()
            ->where('address_id', $address->getKey())
            ->whereKeyNot($pivot->getKey());
    }
}
