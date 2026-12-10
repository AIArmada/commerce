<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\ReferenceData\Actions;

use AIArmada\CommerceSupport\Features\ReferenceData\Api\ReferenceDataWriteApi;

final readonly class EloquentReferenceDataWriteApi implements ReferenceDataWriteApi
{
    public function __construct(
        private SeedCurrenciesAction $currencies,
        private SeedLanguagesAction $languages,
        private SeedTimezonesAction $timezones,
    ) {}

    public function seedCurrencies(): array
    {
        return $this->currencies->execute();
    }

    public function seedLanguages(): array
    {
        return $this->languages->execute();
    }

    public function seedTimezones(): array
    {
        return $this->timezones->execute();
    }
}
