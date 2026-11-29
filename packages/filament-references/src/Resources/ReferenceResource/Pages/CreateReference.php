<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateReference extends CreateRecord
{
    protected static string $resource = ReferenceResource::class;
}
