## Description

<!-- Provide a clear and concise description of what this PR does -->

## Related Issue

<!-- Link to the issue this PR addresses. Use "Fixes #123" to auto-close the issue when merged -->

Fixes #

## Type of Change

<!-- Check all that apply -->

- [ ] 🐛 Bug fix (non-breaking change which fixes an issue)
- [ ] ✨ New feature (non-breaking change which adds functionality)
- [ ] 💥 Breaking change (fix or feature that would cause existing functionality to not work as expected)
- [ ] 📚 Documentation update
- [ ] 🎨 Code style update (formatting, renaming)
- [ ] ♻️ Refactoring (no functional changes)
- [ ] ⚡ Performance improvement
- [ ] ✅ Test update
- [ ] 🔧 Configuration change
- [ ] 🏗️ Infrastructure change

## Affected Packages

<!-- List behaviorally affected packages or consumers not apparent from the changed files. CI detects changed packages. -->

## Changes Made

<!-- Describe the changes in detail. Use bullet points for multiple changes -->

- 
- 
- 

## Testing

<!-- Describe the tests you ran and how reviewers can reproduce -->

### Test Coverage

- [ ] Unit tests added/updated
- [ ] Feature tests added/updated
- [ ] Browser tests added/updated (for Filament plugins)
- [ ] Manual testing completed

### How to Test

```bash
# Commands to test this change
vendor/bin/pest --parallel tests/src/<Area>
vendor/bin/pint --test <changed-path>
vendor/bin/rector --dry-run <changed-path>
vendor/bin/phpstan analyse packages/<pkg>/src
```

## Screenshots (if applicable)

<!-- Add screenshots for UI changes -->

## Verification Evidence

<!-- Link CI results and disclose checks that were not run. Explain any remaining documentation or behavior changes. -->

## Breaking Changes

<!-- If this is a breaking change, describe the impact and migration path -->

### Migration Guide

```php
// Before (old code)


// After (new code)

```

## Additional Notes

<!-- Any additional information, considerations, or context -->

## Checklist for Maintainers

<!-- For maintainer use only -->

- [ ] Reviewed code changes
- [ ] Checked test coverage
- [ ] Verified documentation updates
- [ ] Confirmed no breaking changes (or properly documented)
- [ ] Updated CHANGELOG.md
- [ ] Assigned appropriate labels
- [ ] Milestone set (if applicable)
