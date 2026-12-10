<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use LogicException;

final readonly class UpdateAuthUser
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(RecordReference $record, array $attributes): RecordReference
    {
        $user = EloquentRecordReference::resolve($record);

        if ($user === null) {
            throw new LogicException('A persisted user is required.');
        }

        $user->fill($attributes);
        $user->saveOrFail();

        $reference = EloquentRecordReference::fromModel($user);

        if ($reference === null) {
            throw new LogicException('A persisted user is required.');
        }

        return $reference;
    }
}
