# Filament References

Register `AIArmada\FilamentReferences\FilamentReferencesPlugin::make()` on the panel. The adapter has no domain tables. Keep Reference reads owner-scoped, use its guarded save/delete lifecycle, and delegate contributor/status writes to core actions. Only explicitly configured morph types may be selected for contributor management.
