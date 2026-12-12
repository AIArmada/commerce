<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Tests\MembershipTestCase;

uses(MembershipTestCase::class);

it('rejects status transitions when the persisted status attribute is absent', function (): void {
    $invitation = new MembershipInvitation;
    $invitation->exists = true;

    $invitation->transitionStatusTo(InvitationStatus::Accepted);
})->throws(LogicException::class, 'A persisted invitation must have a valid status before it can transition.');
