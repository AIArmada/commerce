<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\ReferenceData\Actions\SeedCurrenciesAction;
use AIArmada\CommerceSupport\Features\ReferenceData\Actions\SeedLanguagesAction;
use AIArmada\CommerceSupport\Features\ReferenceData\Actions\SeedTimezonesAction;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Currency;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Language;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Timezone;

it('seeds the shared reference catalogues idempotently', function (): void {
    $currencies = app(SeedCurrenciesAction::class);
    $languages = app(SeedLanguagesAction::class);
    $timezones = app(SeedTimezonesAction::class);

    $currencies->execute();
    $languages->execute();
    $timezones->execute();

    expect(Currency::count())->toBeGreaterThan(150)
        ->and(Language::count())->toBeGreaterThan(100)
        ->and(Timezone::count())->toBeGreaterThan(300)
        ->and(Currency::where('code', 'MYR')->exists())->toBeTrue()
        ->and(Currency::where('code', 'AAD')->exists())->toBeFalse()
        ->and(Language::where('code', 'ms')->exists())->toBeTrue()
        ->and(Timezone::where('name', 'Asia/Kuala_Lumpur')->exists())->toBeTrue();

    expect($currencies->execute()['created'])->toBe(0)
        ->and($languages->execute()['created'])->toBe(0)
        ->and($timezones->execute()['created'])->toBe(0);
});
