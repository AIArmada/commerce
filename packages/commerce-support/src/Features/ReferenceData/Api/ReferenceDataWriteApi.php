<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\ReferenceData\Api;

interface ReferenceDataWriteApi
{
    /** @return array{created:int, updated:int, skipped:int} */
    public function seedCurrencies(): array;

    /** @return array{created:int, updated:int, skipped:int} */
    public function seedLanguages(): array;

    /** @return array{created:int, updated:int, skipped:int} */
    public function seedTimezones(): array;
}
