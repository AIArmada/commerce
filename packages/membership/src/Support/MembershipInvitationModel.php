<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\Membership\Models\MembershipInvitation;
use InvalidArgumentException;

final readonly class MembershipInvitationModel
{
    /** @return class-string<MembershipInvitation> */
    public static function resolve(): string
    {
        $class = config('membership.models.invitation', MembershipInvitation::class);

        if (! is_string($class) || ! is_a($class, MembershipInvitation::class, true)) {
            throw new InvalidArgumentException('Configured invitation model must extend MembershipInvitation.');
        }

        return $class;
    }

    public static function make(): MembershipInvitation
    {
        $class = self::resolve();

        return new $class;
    }
}
