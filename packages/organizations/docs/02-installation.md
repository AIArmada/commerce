---
title: Organizations Installation
---

## Install

Require the package together with its required support and membership
dependencies:

```bash
composer require aiarmada/organizations
php artisan migrate
```

The package registers its service provider through Laravel package discovery
and publishes the `organizations` configuration file through the package tools
conventions.

## Application integration

Bind `AIArmada\Organizations\Resolvers\CurrentOrganizationResolver` to the
application resolver, then apply
`AIArmada\Organizations\Http\Middleware\CurrentOrganizationMiddleware` to
routes that need organization context.

Host bindings for `CurrentOrganizationResolver` and `OwnerResolverInterface` take precedence. Organizations supplies the configured current-organization resolver when none is bound and replaces Commerce Support's default `NullOwnerResolver` with `OrganizationOwnerResolver`.
