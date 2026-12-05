<?php

declare(strict_types=1);

namespace AIArmada\Membership\Data;

use Illuminate\Database\Eloquent\Model;

final readonly class InvitationActorData
{
    public function __construct(
        public string $id,
        public ?string $email = null,
        public bool $emailVerified = false,
    ) {}

    public static function fromUser(Model $user): self
    {
        $email = method_exists($user, 'getEmailForVerification') ? $user->getEmailForVerification() : null;

        return new self(
            id: (string) $user->getKey(),
            email: is_string($email) ? $email : null,
            emailVerified: method_exists($user, 'hasVerifiedEmail') && $user->hasVerifiedEmail() === true,
        );
    }
}
