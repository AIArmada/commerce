<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\Membership\Models\MembershipApplication;
use InvalidArgumentException;

final readonly class MembershipApplicationModel
{
    /** @return class-string<MembershipApplication> */
    public static function resolve(): string
    {
        $class = config('membership.models.application', MembershipApplication::class);

        if (! is_string($class) || ! is_a($class, MembershipApplication::class, true)) {
            throw new InvalidArgumentException('Configured application model must extend MembershipApplication.');
        }

        return $class;
    }

    public static function make(): MembershipApplication
    {
        $class = self::resolve();

        return new $class;
    }
}
