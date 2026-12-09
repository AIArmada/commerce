<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Filament\Concerns;

trait VerifiesRelationManagerOwnerContext
{
    use VerifiesRecordOwnerContext;

    protected function ownerGuardedPropName(): string
    {
        return 'ownerRecord';
    }

    protected function failOwnerGuard(): void
    {
        abort(403);
    }
}
