---
title: Country Tax Systems
---

# Country Tax Systems

Country tax systems provide metadata, default calculation flags, optional rate filtering and starter presets. A preset is a starting configuration, not a determination of legal tax liability. Review registration, exemptions, product classification, jurisdiction and effective dates before use.

## Install a preset

```bash
php artisan tax:install-country --list
php artisan tax:install-country SG
php artisan tax:install-country MY --default
# When owner scoping is enabled, select a scope explicitly if none is resolved:
php artisan tax:install-country MY --global
php artisan tax:install-country SG --owner-type=merchant --owner-id=<persisted-id>
```

The installer writes to the active owner, or the explicit global scope. Existing classes and zones are never overwritten. Rates are created only for newly installed zones to avoid silently adding extra charges to merchant-managed zones. The default option marks a newly created primary zone and clears previous default flags in the same strict owner scope; a rerun does not change an existing zone. In owner-scoped installations an unresolved CLI context fails unless explicit global or a persisted owner tuple is supplied.

The Filament tax zone page offers the same installer.

## Defaults and calculation context

For pricing and shipping flags, precedence is explicit context, explicit zone override, registered country defaults, then global settings. Disable country defaults with `TAX_USE_COUNTRY_DEFAULTS=false`.

Use ISO2 codes and the configured address priority. Address aliases are supported without requiring the addressing package. `calculated_at` accepts a DateTimeInterface; rate windows are inclusive at the start and exclusive at the end. Effective timestamps are stored and compared as UTC instants (the Filament fields display UTC). A shared calculation memo captures one instant when no explicit time is supplied; flushing the memo resets that instant. Countries, states and postcode patterns are canonicalized on write; retain postcodes with leading zeros as strings.

EU reverse-charge filtering requires a matching VAT ID format, verified registration supplied by a trusted application workflow (`customer_tax_id_verified`), B2B eligibility and different EU seller and buyer countries. All of `seller_country`, `is_b2b`, `customer_tax_id_verified` and `designated_area_exempt` must originate from trusted server-side application workflows. Never merge untrusted checkout input into the tax context. Format validation alone does not verify registration or determine legal eligibility.

## Add a country

For simple VAT/GST countries, add a definition to `resources/countries.php` with ISO2 code, name, currency, flags, optional tax ID pattern and rates in basis points (one fractional decimal place is supported). For custom behavior, implement `CountryTaxSystemInterface` and register the class in `tax.countries.systems`. Configured classes override data definitions for the same country.

## Preset limitations

US presets create state zones but no tax rates: configure nexus and the relevant jurisdictional rates before use. Canadian provincial rules and shipping tax treatment must be reviewed; Quebec QST is stored as 997.5 basis points (9.975%) without rounding the statutory rate. Malaysia designated-area postcodes do not establish exemption eligibility. The preset retains standard rates in those zones and applies zero tax only when the trusted application supplies `designated_area_exempt: true` for an eligible supply. Do not accept that flag from untrusted checkout input. Tax rates and classifications are not automatically updated.

The rate-filter contract receives immutable `CountryTaxRateData` and `CountryTaxZoneData` instead of Eloquent objects. Filters may select existing rate IDs only; they cannot mutate persisted rates or inject synthetic rates.

### Rate review sources

- [Royal Malaysian Customs service tax FAQ](https://mysst.customs.gov.my/faq-expansion-of-service-tax-scope-2025/): designated-area construction services can remain taxable.
- [Canada Revenue Agency rate table](https://www.canada.ca/en/revenue-agency/services/tax/businesses/topics/gst-hst-businesses/charge-collect-which-rate/calculator.html): Quebec QST and provincial rates.
- [Vietnam Resolution 204/2025/QH15](https://english.luatvietnam.vn/tai-chinh/resolution-204-2025-qh15-vat-reduction-403956-d1.html): eligible 8% VAT relief from July 1, 2025 through December 31, 2026. The `reduced` class represents only eligible supplies; scheduled fallback is 10%.
- [Indonesia VAT summary](https://taxsummaries.pwc.com/Indonesia/Corporate/Other-taxes): the effective 11% rate is distinct from 12% on applicable luxury goods.

When zone resolution selects a single-country zone, its jurisdiction determines the country system, even if an incompatible address was supplied. Equal-priority owned zones take precedence over global zones when both are visible; explicit zone priority still controls other comparisons. Transaction currency remains independent of tax jurisdiction: pass the actual checkout currency explicitly.

- [Royal Malaysian Customs sales tax FAQ](https://mysst.customs.gov.my/faq-sales-tax/): the `sales-5` and `sales-10` classes apply only to eligible taxable goods; `standard` and `reduced` represent 8% and 6% service tax.
- [IRAS GST business search](https://mytax.iras.gov.sg/ESVWeb/default.aspx?lang=en&target=GSTListingSearch): supported Singapore registration number and UEN formats. Format validation is not registration verification.
- [Thailand VAT extension](https://www.bdo.th/en-gb/insights/thailand-tax-and-legal-alert-extension-for-7-vat-up-to-30-september-2027): 7% scheduled through September 30, 2027 local time, then 10% unless extended again. Review future legislative changes before the expiry.

- [European Commission VAT rules and rates](https://europa.eu/youreurope/business/finance-and-tax/vat/vat-rules-rates/index_en.htm): all 27 EU members have starter country presets; Greek country code GR uses VAT prefix EL. The reduced class represents one illustrative applicable rate, not every possible reduced rate or territory.
- [EU VAT number formats](https://www.gov.uk/guidance/vat-eu-country-codes-vat-numbers-and-vat-in-other-languages): format checks only, not verification of active registration.
