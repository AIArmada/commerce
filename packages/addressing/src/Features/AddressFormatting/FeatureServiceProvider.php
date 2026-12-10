<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressFormatting;

use AIArmada\Addressing\Contracts\AddressFormatter;
use AIArmada\Addressing\Contracts\AddressNavigationLinks;
use AIArmada\Addressing\Contracts\AddressNormalizer;
use AIArmada\Addressing\Contracts\AddressValidator;
use AIArmada\Addressing\Features\AddressFormatting\Actions\BuildAddressNavigationLinksAction;
use AIArmada\Addressing\Features\AddressFormatting\Actions\FormatAddressAction;
use AIArmada\Addressing\Features\AddressFormatting\Actions\NormalizeAddressDataAction;
use AIArmada\Addressing\Features\AddressFormatting\Actions\ValidateAddressAction;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(AddressFormatter::class, FormatAddressAction::class);
        $app->singleton(AddressNavigationLinks::class, BuildAddressNavigationLinksAction::class);
        $app->singleton(AddressNormalizer::class, NormalizeAddressDataAction::class);
        $app->singleton(AddressValidator::class, ValidateAddressAction::class);
    }
}
