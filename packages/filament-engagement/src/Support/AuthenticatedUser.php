<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Support;

use AIArmada\Engagement\Contracts\CanInteract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;

final class AuthenticatedUser
{
    public static function resolve(): Model
    {
        $user = auth()->user();

        if (! $user instanceof Model) {
            throw new AuthenticationException('You must be signed in to perform this action.');
        }

        return $user;
    }

    public static function resolveActor(): Model & CanInteract
    {
        $user = self::resolve();

        if (! $user instanceof CanInteract) {
            throw new AuthorizationException('The signed-in user cannot perform engagement actions.');
        }

        return $user;
    }
}
