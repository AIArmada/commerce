<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\UserPreferences\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpdateSavedSearch
{
    /** @param array<string,mixed> $content */
    public function execute(Model & Authenticatable $user, string $id, array $content): SavedSearch
    {
        if (! $user->exists || $user->getConnection() !== (new SavedSearch)->getConnection()) {
            throw new InvalidArgumentException('User must be persisted.');
        }

        return $user->getConnection()->transaction(function () use ($user, $id, $content): SavedSearch {
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $search = SavedSearch::query()->whereMorphedTo('user', $user)->whereKey($id)->lockForUpdate()->firstOrFail();

            if (! $search->fill($content)->saveOrFail()) {
                throw new RuntimeException('Saved search update failed.');
            }

            return $search;
        });
    }
}
