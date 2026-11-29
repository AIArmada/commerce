<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use Filament\Resources\Pages\EditRecord;

final class EditReference extends EditRecord
{
    protected static string $resource = ReferenceResource::class;
}
