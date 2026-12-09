<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Invitations\Queries;

use AIArmada\Feedback\Features\Invitations\Api\InvitationsApi;
use AIArmada\Feedback\Features\Invitations\Models\FeedbackInvitation;

final readonly class EloquentInvitationsApi implements InvitationsApi
{
    public function invitationModelClass(): string
    {
        return FeedbackInvitation::class;
    }
}
