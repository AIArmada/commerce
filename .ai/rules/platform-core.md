---
paths:
  - packages/commerce-support/**
---

# Platform Core

Commerce Support is a shared foundation independent of concrete downstream packages. Use native Laravel providers and contracts for composition. Do not use development metadata for runtime discovery or registration.

Keep platform primitives independent of concrete feature and host implementations; apply the root Dune development skill to packages.

Preserve native Laravel optimization and configuration caching. Changes to shared runtime mechanics require focused behavioral regression tests.
