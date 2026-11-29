---
title: Installation
---

# Installation

Install the package with `composer require aiarmada/filament-references`. Run the core reference and Spatie Media Library migrations. Register the plugin in your panel:

```php
use AIArmada\FilamentReferences\FilamentReferencesPlugin;
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel->plugin(FilamentReferencesPlugin::make());
}
```

Publish configuration with `php artisan vendor:publish --tag=filament-references-config`.
