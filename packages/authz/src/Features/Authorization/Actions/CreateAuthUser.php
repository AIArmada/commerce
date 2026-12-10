<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class CreateAuthUser
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(string $userModel, array $attributes): RecordReference
    {
        if (! is_a($userModel, Model::class, true)) {
            throw new InvalidArgumentException('The configured user must be an Eloquent model.');
        }

        $user = new $userModel;
        $user->fill($attributes);
        $user->saveOrFail();

        $reference = EloquentRecordReference::fromModel($user);

        if ($reference === null) {
            throw new LogicException('A persisted user is required.');
        }

        return $reference;
    }
}
