<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Enums;

enum ReferralInviteLandingOutcome: string
{
    case Accepted = 'accepted';
    case Unavailable = 'unavailable';
    case Revoked = 'revoked';
    case Expired = 'expired';
    case AlreadyClaimed = 'already_claimed';
    case ProgramInactive = 'program_inactive';
    case SelfInvite = 'self_invite';
    case NoVerifiedContact = 'no_verified_contact';
    case ContactMismatch = 'contact_mismatch';
}
