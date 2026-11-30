<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;

final class CommunicationTemplatePolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationTemplate::class);
    }

    public function view(mixed $user, CommunicationTemplate $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationTemplate $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationTemplate $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
