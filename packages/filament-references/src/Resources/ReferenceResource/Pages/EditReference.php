<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentReferences\Resources\ReferenceResource;
use Filament\Resources\Pages\EditRecord;

final class EditReference extends EditRecord
{
    use VerifiesRecordOwnerContext;

    protected static string $resource = ReferenceResource::class;

    protected function failOwnerGuard(): void
    {
        abort(403);
    }
}
