<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\States\Activated;
use AIArmada\Ticketing\States\Issued;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final readonly class ActivatePassAction
{
    public function handle(Pass $pass): Pass
    {
        return $pass->getConnection()->transaction(function () use ($pass): Pass {
            /** @var Pass $locked */
            $locked = OwnerUiScope::apply(Pass::query(), includeGlobal: false)
                ->whereKey($pass->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status instanceof Activated) {
                return $locked;
            }

            if ($locked->status instanceof Issued && ! $locked->isValid()) {
                throw new AuthorizationException('A pass with an invalid registration cannot be activated.');
            }

            $locked->activated_at ??= CarbonImmutable::now();
            $locked->requireState()->transitionTo(Activated::class);

            if ($locked->isDirty('status')) {
                throw new RuntimeException('Pass state transition was cancelled.');
            }

            return $locked;
        });
    }
}
