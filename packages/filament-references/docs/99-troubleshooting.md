---
title: Troubleshooting
---

# Troubleshooting

If the resource is missing, check plugin registration, `resources.references.enabled`, the active owner context and the core policy. If editing is unavailable, check read-only mode and update authorization. For missing contributor actions, configure `features.contributor_types`. For upload errors, verify the media migrations and disk configuration. Do not bypass owner scopes or validation to resolve errors.
