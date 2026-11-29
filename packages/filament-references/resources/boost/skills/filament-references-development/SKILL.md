---
name: filament-references-development
description: Extend the Filament v5 reference admin adapter with owner-scoped UI and guarded domain writes.
---

# Filament References development

Use ReferenceResource for works, editions and parts. Keep forms, infolists, tables and page actions thin. Do not create domain models or migrations in this adapter. Use core Reference policies and guarded lifecycle, TransitionReferenceStatus and SyncReferenceContributors. Never remove owner scopes or use bulk query writes. Configure only approved contributor morph types. Run the package architecture checks and affected Pest tests.
