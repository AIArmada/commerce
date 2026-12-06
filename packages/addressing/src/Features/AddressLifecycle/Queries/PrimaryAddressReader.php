<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Queries;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Support\ModelResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

final readonly class PrimaryAddressReader
{
    public function attachment(string $subjectType, string $subjectId, ?string $type = null): ?Addressable
    {
        $class = Relation::getMorphedModel($subjectType) ?? $subjectType;

        if (! Str::isUuid($subjectId) || ! is_a($class, Model::class, true)) {
            return null;
        }

        $subject = new $class;

        if ($subject->getMorphClass() !== $subjectType || ! $subject->newQuery()->whereKey($subjectId)->exists()) {
            return null;
        }

        return ModelResolver::addressableClass()::query()
            ->forOwner()
            ->where('addressable_type', $subjectType)
            ->where('addressable_id', $subjectId)
            ->when($type !== null, static fn (Builder $query) => $query->where('type', $type))
            ->where('is_primary', true)
            ->validNow()
            ->whereHas('address', static fn (Builder $query) => $query->forOwner())
            ->with(['address' => static fn (Builder $query) => $query->forOwner()->with(['country', 'state'])])
            ->orderBy('id')
            ->first();
    }

    public function address(string $subjectType, string $subjectId, ?string $type = null): ?Address
    {
        $address = $this->attachment($subjectType, $subjectId, $type)?->address;

        return $address instanceof Address ? $address : null;
    }
}
