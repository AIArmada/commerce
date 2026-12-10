---
paths:
  - src/**
  - config/**
  - tests/**
---

# Laravel Package Architecture Rules (`AIArmada\FilamentEngagement`)

## Layout
This package uses **modular layout (`src/Features/*`)**. Every feature declares `feature.json`; cross-feature imports go strictly through `Features/<Name>/Api/`.

## Package-Safety Laws
- Never import host application code (`App\\*`) inside `src/`.
- Never mutate host globals (`Model::shouldBeStrict()`, `Model::unguard()`, `DB::prohibitDestructiveCommands()`, `Date::use()`).
- Never call `env()` outside `config/`, `sleep()`/`Sleep::sleep()`, `dd()`/`dump()`/`ray()`, or add inline `@phpstan-ignore` suppressions.
- Never keep backward-compatibility shims, legacy wrappers, or leftover dead files; update callers and delete superseded code in the same change.
- Keep `src/Contracts/` and `src/Data/` free of Eloquent models, `Illuminate\\Http\\*`, Actions, and Drivers.
- From the Commerce monorepo root, run `vendor/bin/dune architecture`, the root Level 8 PHPStan check, affected Pest tests and scoped Pint before declaring done. Independent applications choose their own development tooling.
