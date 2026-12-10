<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Database\Seeders;

use AIArmada\CommerceSupport\Features\ReferenceData\Api\ReferenceDataWriteApi;
use Illuminate\Database\Seeder;

final class LanguageSeeder extends Seeder
{
    public function run(): void
    {
        app(ReferenceDataWriteApi::class)->seedLanguages();
    }
}
