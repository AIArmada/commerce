<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation\EntryPoints\Auth;

use Illuminate\Auth\SessionGuard as BaseSessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;

class SessionGuard extends BaseSessionGuard
{
    public function quietLogin(Authenticatable $user): void
    {
        $this->updateSession($user->getAuthIdentifier());

        $this->user = $user;
        $this->loggedOut = false;
    }

    public function quietLogout(): void
    {
        $this->clearUserDataFromStorage();
        $this->user = null;
        $this->loggedOut = true;
    }
}
