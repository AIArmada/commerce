<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Support\Policies;

use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;

class AffiliateSupportTicketPolicy
{
    public function viewAny(mixed $user): bool
    {
        return $user !== null;
    }

    public function view(mixed $user, AffiliateSupportTicket $ticket): bool
    {
        return $user !== null;
    }

    public function create(mixed $user): bool
    {
        return $user !== null;
    }

    public function update(mixed $user, AffiliateSupportTicket $ticket): bool
    {
        return $user !== null;
    }

    public function delete(mixed $user, AffiliateSupportTicket $ticket): bool
    {
        return $user !== null;
    }
}
