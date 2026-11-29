---
title: Configuration
---

# Configuration

`navigation.enabled`, `navigation.group` and `navigation.sort` control navigation. `resources.references.enabled` registers the resource; `resources.references.read_only` disables create, edit, delete and custom mutations. `features.media` enables cover/gallery components. `features.contributor_types` is an associative array mapping explicitly approved Eloquent morph types to display labels; it is empty by default. Only configure contributor models with appropriate owner scoping or intentionally shared records. Core `references.owner` settings remain authoritative.
