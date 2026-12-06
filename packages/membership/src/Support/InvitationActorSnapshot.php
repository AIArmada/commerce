<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\Membership\Data\InvitationActorData;
use Illuminate\Database\Eloquent\Model;

final readonly class InvitationActorSnapshot
{
    public static function fromUser(Model $user): InvitationActorData
    {
        $email = method_exists($user, 'getEmailForVerification') ? $user->getEmailForVerification() : null;

        return new InvitationActorData(
            id: (string) $user->getKey(),
            email: is_string($email) ? $email : null,
            emailVerified: method_exists($user, 'hasVerifiedEmail') && $user->hasVerifiedEmail() === true,
        );
    }
}
