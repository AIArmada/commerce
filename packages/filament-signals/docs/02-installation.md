---
title: Installation
---

# Installation

## 1. Install Package

```bash
composer require aiarmada/filament-signals
```

## 2. Publish Config (Optional)

```bash
php artisan vendor:publish --tag=filament-signals-config
```

## 3. Register Plugin In Filament Panel

```php
use AIArmada\FilamentSignals\FilamentSignalsPlugin;

public function panel(Panel $panel): Panel
{
    return $panel->plugins([
        FilamentSignalsPlugin::make(),
    ]);
}
```

## 4. Ensure Signals Package Is Installed

The plugin depends on Signals models/services and underlying signals tables.

## 5. Include report views in the panel theme

Use Filament's custom theme setup and include the package's Blade views in the theme's Tailwind source paths. For a theme at `resources/css/filament/admin/theme.css`:

```css
@source '../../../../vendor/aiarmada/filament-signals/resources/views/**/*.blade.php';
```

Build the host theme and register it using Filament's `viteTheme()` configuration. This ensures responsive grids, horizontal table scrolling, and report visualization utilities are included in the compiled CSS.
