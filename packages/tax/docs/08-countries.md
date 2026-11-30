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

Seed Addressing reference data first. Use the canonical AddressData DTO or its array representation and the configured address priority. Addressing resolves ISO2 codes, canonical IDs, state identities and validated area assignments. `calculated_at` accepts a DateTimeInterface; rate windows are inclusive at the start and exclusive at the end. Effective timestamps are stored and compared as UTC instants (the Filament fields display UTC). A shared calculation memo captures one instant when no explicit time is supplied; flushing the memo resets that instant. Jurisdictions reference canonical country/state IDs and Addressing areas; postal hints do not establish local coverage.

EU reverse-charge filtering requires a matching VAT ID format, verified registration supplied by a trusted application workflow (`customer_tax_id_verified`), B2B eligibility, different EU seller and buyer countries, and an explicit trusted per-supply `eu_cross_border_relief_eligible: true` determination. A verified VAT ID alone is not sufficient: for goods, the application must establish the applicable intra-Community supply conditions (including transport and reporting); for services, the place-of-supply and reverse-charge conditions must be established separately. See [European Commission cross-border VAT](https://europa.eu/youreurope/business/finance-and-tax/vat/cross-border-vat/) and [VAT Directive](https://eur-lex.europa.eu/legal-content/EN/TXT/HTML/?uri=CELEX%3A02006L0112-20250414). All of `seller_country`, `is_b2b`, `customer_tax_id_verified`, `eu_cross_border_relief_eligible` and `designated_area_exempt` must originate from trusted server-side application workflows. Never merge untrusted checkout input into the tax context. Format validation alone does not verify registration or determine legal eligibility.

## Add a country

For simple VAT/GST countries, add a definition to `resources/countries.php` with ISO2 code, name, currency, flags, optional tax ID pattern and rates in basis points (one fractional decimal place is supported). For custom behavior, implement `CountryTaxSystemInterface` and register the class in `tax.countries.systems`. Configured classes override data definitions for the same country.

## Preset limitations

US presets create state zones and an explicitly selectable state-baseline tax class; configure nexus, product eligibility, shipping and local rates before use. Canadian provincial rules and shipping tax treatment must be reviewed; Quebec QST is stored as 997.5 basis points (9.975%) without rounding the statutory rate. Malaysia designated areas reference canonical Addressing areas, and coverage alone does not establish exemption eligibility. The preset retains standard rates in those zones and applies zero tax only when the trusted application supplies `designated_area_exempt: true` for an eligible supply. Do not accept that flag from untrusted checkout input. Tax rates and classifications are not automatically updated.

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

- [European Commission VAT rules and rates](https://europa.eu/youreurope/business/finance-and-tax/vat/vat-rules-rates/index_en.htm): all 27 EU members have starter country presets; Greek country code GR uses VAT prefix EL. Reduced and special-rate classes represent selectable national rate bands, not automatic eligibility or comprehensive territorial coverage. Numeric class suffixes identify a rate band; merchants must map products to eligible classes separately in each jurisdiction.
- [EU VAT number formats](https://www.gov.uk/guidance/vat-eu-country-codes-vat-numbers-and-vat-in-other-languages): format checks only, not verification of active registration.

## International rate review — 30 November 2026

The following starter presets are based on the current general VAT rate, not special-sector regimes. Pricing and shipping flags are configurable defaults, not legal conclusions. Tax ID labels without a format pattern are metadata only; a nonempty value is not verification. No automated registration or liability determination is provided.

| Country | Currency | Standard | Other positive rate bands included | Review source |
| --- | --- | ---: | --- | --- |
| KR | KRW | 10% | — | [PwC Korea](https://taxsummaries.pwc.com/Republic-of-Korea/Corporate/Other-taxes) |
| TW | TWD | 5% | — | [PwC rate table](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) |
| KH | KHR | 10% | — | [Cambodia law](https://cambodiantr.gov.kh/en/document/?title=law-on-taxation), [PwC Cambodia](https://taxsummaries.pwc.com/Cambodia/Corporate/Other-taxes) |
| LA | LAK | 10% | — | [PwC Laos](https://taxsummaries.pwc.com/lao-pdr/corporate/other-taxes) |
| AE | AED | 5% | — | [PwC rate table](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) |
| SA | SAR | 15% | — | [PwC rate table](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) |
| BH | BHD | 10% | — | [PwC rate table](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) |
| OM | OMR | 5% | — | [PwC rate table](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) |
| CH | CHF | 8.1% | 2.6%, 3.8% accommodation | [Swiss FTA](https://www.estv.admin.ch/en/vat-rates-switzerland) |
| NO | NOK | 25% | 15% food, 12% eligible services | [Norwegian Tax Administration](https://www.skatteetaten.no/en/rates/value-added-tax/?year=2026) |
| ZA | ZAR | 15% | — | [SARS](https://www.sars.gov.za/types-of-tax/value-added-tax/) |

EU national rate bands were compared with the [European Commission table](https://europa.eu/youreurope/business/finance-and-tax/vat/vat-rules-rates/index_en.htm), supplemented by the [Estonian tax authority](https://www.emta.ee/en/business-client/taxes-and-payment/value-added-tax/vat-rates-and-supply-exempt-tax), [Finnish tax authority](https://www.vero.fi/en/businesses-and-corporations/taxes-and-charges/vat/rates-of-vat/) and [Lithuanian Ministry of Finance](https://finmin.lrv.lt/en/competence-areas/taxation/main-taxes/value-added-tax/). Sweden's food class is 6% from April 1, 2026 through December 31, 2027, reverting to 12% unless extended ([Swedish Tax Agency](https://www.skatteverket.se/servicelankar/otherlanguages/inenglish/businessesandemployers/startingandrunningaswedishbusiness/declaringtaxesbusinesses/vat/vatratesongoodsandservices.4.676f4884175c97df419255d.html), [OECD 2026](https://www.oecd.org/en/publications/tax-policy-reforms-2026_43d18a55-en/full-report/tax-policy-reforms_82075677.html)). Ireland's 9% class is selectable for eligible restaurant and catering services from July 1, 2026 ([Revenue](https://www.revenue.ie/en/vat/vat-on-services/restaurant-catering-and-canteen-services/index.aspx)); accommodation remains at 13.5%. Greek island rates are not national rates and require separately reviewed zones ([Greek Ministry of Finance](https://minfin.gov.gr/en/tax-policy/tax-guide/value-added-tax-vat/)).

Malaysia's 6% rental/leasing rate from January 1, 2026 is already representable by the reduced class ([PwC Malaysia 2026/2027](https://www.pwc.com/my/en/publications/mtb/service-tax.html)). Canada's provincial standard rates match the [CRA table](https://www.canada.ca/en/revenue-agency/services/tax/businesses/topics/gst-hst-businesses/charge-collect-which-rate/calculator.html). Current national rates do not constitute a complete historical rate series.

Existing installed presets are intentionally not overwritten by an installation rerun. Review existing merchant-owned rates separately when laws change. Never treat the absence of an applicable rate, an uninstalled country, or an unverified registration as legal evidence of zero tax.

### Additional existing-country checks

- Vietnam has a permanent 5% band for eligible supplies, distinct from the temporary 8% relief for selected ordinarily 10%-rated supplies ([PwC Vietnam](https://taxsummaries.pwc.com/Vietnam/Individual/Other-taxes), [Resolution 204/2025/QH15](https://english.luatvietnam.vn/tai-chinh/resolution-204-2025-qh15-vat-reduction-403956-d1.html)).
- Thailand's 7% rate remains scheduled through September 30, 2027 under Royal Decree No. 807 ([Forvis Mazars](https://www.forvismazars.com/th/en/insights/doing-business-in-thailand/tax/thailand-maintains-7-vat-rate-for-another-year)).
- Indonesia's 11% effective ordinary VAT rate and 12% rate for applicable luxury goods are distinct from separate luxury sales tax ([PwC Indonesia](https://taxsummaries.pwc.com/indonesia/corporate/other-taxes)).
- Singapore's 9% GST ([Ministry of Finance](https://www.mof.gov.sg/policies/taxes/goods-and-services-tax/)) and UK VAT rates of 20% and 5% ([HM Treasury](https://www.gov.uk/government/publications/budget-2026-overview-of-tax-legislation-and-rates-ootlar/annex-a-rates-and-allowances)) remain current.
- Royal Malaysian Customs confirms the rental/leasing rate of 6% effective January 1, 2026 ([MySST](https://mysst.customs.gov.my/Background/)).

### Further rate and registration review

- Latvia: the `essential-food` class is limited to qualifying bread, milk, poultry and eggs under Annex 2. It is 12% from July 1, 2026 through June 30, 2027 local time, with the ordinary 21% rate outside that pilot period ([Ministry of Finance](https://www.fm.gov.lv/en/changes-taxation-and-finances-2026)). Do not assign this class to other food products automatically.
- Ireland: the 4.8% livestock VAT rate is distinct from the farmers' flat-rate compensation scheme. The 9% band applies to eligible restaurant, catering and hairdressing services from July 1, 2026; not all food/drinks qualify ([Revenue current rates](https://www.revenue.ie/en/vat/vat-rates/search-vat-rates/current-VAT-rates.aspx), [second reduced rate](https://www.revenue.ie/en/vat/vat-rates/what-are-vat-rates/second-reduced-rate-vat.aspx)).
- Lithuania: the general reduced bands are 12% and 5% from January 2026, as listed in the European Commission's national table; verify specific product eligibility with national authorities.
- UAE: 15-digit TRN ([FTA](https://tax.gov.ae/en/content/uae.einvoicing.aspx)); Saudi Arabia: 15 digits beginning and ending in 3 ([ZATCA implementation standard](https://zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_XML_Implementation_Standard_%20vTrack.pdf)); Switzerland: CHE enterprise identifier plus MWST, TVA or IVA ([FTA](https://www.estv.admin.ch/fr/numero-identification-des-entreprises-ide)); Norway: nine-digit organisation number plus MVA ([Tax Administration](https://www.skatteetaten.no/en/business-and-organisation/start-and-run/rutiner-regnskap-og-kassasystem/cash-register-systems/faq-concerning-new-cash-register-systems/)); South Africa: 10-digit VAT number ([SARS](https://www.sars.gov.za/guide-to-completing-the-value-added-tax-vat201-return/)). These checks are syntactic only and do not establish active VAT registration.

### Bundled review catalog

The registry exposes `bundledReview('AT')`, including source URLs, coverage level and the date of the baseline rate review. `tax:install-country --list` displays the bundled coverage and review date. This is metadata about the package's shipped baseline only, never a certification of a custom system or already installed merchant rates. The US ships an explicit state-baseline preset, not an automatic combined sales tax calculation. Other coverage labels distinguish national starter presets, national presets with EU filtering, and regional starter presets. The review is not exhaustive for product eligibility, historical rates, territories, registration or reporting. When adding a country, add its source entry in `resources/country-reviews.php` and update the review date when its baseline is checked.

Austria's 4.9% basic-food class is limited to the goods specified by law, effective July 1, 2026 local time; its previous rate is 10% ([Austrian government](https://www.usp.gv.at/aktuelles/newsliste/neuer_ustsatz.html)). Greece's national 4% band applies only to the special cases in Annex III; regional 17%, 9%, 4% and 3% rates require eligibility-specific zones ([Ministry of Finance](https://minfin.gov.gr/en/tax-policy/tax-guide/value-added-tax-vat/)). No Greek island rate is installed as a general national rate.

## Review installed rates

```bash
php artisan tax:install-country SE --review
php artisan tax:install-country SE --review --global
php artisan tax:install-country SE --review --owner-type=merchant --owner-id=<persisted-id>
```

The read-only review compares the selected country system's preset with installed rates in the strict owner scope. It compares rate amounts, effective windows (including inactive and historical records), shipping/compound flags and priority for each zone and tax class. It reports missing zones or classes, differing schedules, additional merchant classes and differences in zone geography, priority or active state. Zones with no bundled rates (for example, the US national zone) are explicitly marked as having no baseline, not zero tax.

In Filament, view an installed country tax zone and choose **Review preset rates**. The action requires zone-view and tax-rate-view permissions. Review the reported differences and use the existing authorized rate and class edit/create actions to schedule changes. This report does not establish jurisdiction or product eligibility, and matching rates do not establish liability or compliance. No rates are overwritten by a review. Custom zone codes do not match the preset.

## Approve a future preset transition

After reviewing the installed rate, explicitly schedule a final, non-compound future transition with its existing rate ID (reported by --review) and both the expected existing and reviewed successor rates (basis points):

```bash
php artisan tax:schedule-country-rate TH TH standard <rate-id> 700 1000 2027-09-30T17:00:00Z --confirm
```

Use the same explicit owner/global options as the installer. The action locks the zone, class and rate records, verifies the installed geography and predecessor, rejects conflicting active/future rates and requires the successor to be the final open-ended bundled rate. It closes the existing rate at the exact legal boundary and creates the successor atomically; it never changes the existing rate's historical amount. Repeating a completed transition is rejected. Overdue changes, missing classes, customized or compound schedules, and complex jurisdictional changes require manual review using the existing authorized tax administration actions. This is not a blanket update command.

In Filament, open the existing rate in **Tax Rates** and select **Schedule preset transition**. The selector presents matching future final transitions from the configured country preset, with both percentages and the exact UTC boundary. Zone and rate view, rate update, and rate creation permissions are required; the action rechecks authorization and the reviewed choice on submit. An already scheduled or unsupported rate will not offer a transition. Conflicts detected at execution require manual review.

### Portugal regional VAT and Canadian registration

Portugal's mainland rates remain 23%, 13% and 6%. The Azores (`PT-20`) use 16%, 9% and 4%, and Madeira (`PT-30`) uses 22%, 12% and 4%. The existing `standard`, `reduced-13` and `reduced` classes map to the applicable regional bands; the class identifier `reduced-13` describes the mainland intermediate band, not a fixed rate across regions. Use ISO subdivision codes or the supported region names in the supplied tax address, or explicitly select the applicable zone after determining the legal place of supply. A destination address alone does not establish place of supply for every transaction. Sources: [Portugal 2026 budget](https://www.oe.gov.pt/oe2026/financas-a-lupa/artigos/sabia-que-o-iva-e-um-imposto-a-nivel-europeu/) and [tax authority Circular 25045/2024](https://info.portaldasfinancas.gov.pt/pt/informacao_fiscal/legislacao/instrucoes_administrativas/Documents/Oficio_Circulado_25045_2024.pdf). The latter confirms Madeira's 4% reduced rate from October 1, 2024; some generic government guidance still lists 5%. The presets reflect current rates, not complete historical schedules.

Canada accepts a nine-digit business number used for GST/HST account lookup or the full fifteen-character GST/HST account number (nine digits, RT, four digits). This format check does not confirm registration; use [CRA verification](https://www.canada.ca/en/revenue-agency/services/e-services/digital-services-businesses/confirming-a-gst-hst-account-number.html) where required.

### Latin America baseline expansion

| Country | Currency | General rate | Additional bands |
| --- | --- | ---: | --- |
| Mexico | MXN | 16% | Zero/exempt |
| Chile | CLP | 19% | Zero/exempt |
| Colombia | COP | 19% | 5% eligible supplies |
| Peru | PEN | 18% combined IGV/IPM | Qualifying hospitality MYPE: 10.5% in 2026, 15% in 2027 |
| Uruguay | UYU | 22% | 10% minimum rate |
| Argentina | ARS | 21% | 10.5%, 27% |

See the bundled source catalog for each authority. Mexico's border-zone incentives are not general rates; Colombia's special consumption taxes and Argentina's provincial turnover taxes are not included. Peru's preset represents the combined payable IGV/IPM percentage, not separate statutory components for reporting. Its eligible-hospitality class contains explicit September 2022–2027 relief windows and reverts to 18% in 2028 absent a further extension. It must only be selected after confirming the supplier and transaction eligibility under SUNAT guidance; ordinary hospitality remains at the general rate. The 10% combined rate began September 1, 2022 under [Law 31556](https://busquedas.elperuano.pe/dispositivo/EX/2095516-2); the ordinary 18% baseline applies before that relief. This baseline is not a complete historical series for earlier tax-law regimes. The 2026 and 2027 combined rates include the increasing IPM under [SUNAT guidance](https://www.gob.pe/24217-impuesto-de-promocion-municipal-ipm). Peru's RUC format is exactly eleven digits ([SUNAT registration guidance](https://centrovirtual.sunat.gob.pe/tramites/inscribete-ruc)); this does not verify active registration. Other tax-ID labels do not assert registration validity.

## Layered tax jurisdictions

A base zone is the highest-priority matching exclusive zone. Regional replacement regimes (for example HST or Portugal's regional VAT) remain exclusive. Configure additional independently collected taxes with `is_additive: true`, a unique stable zone code, one country, and `jurisdiction_level` of national, state, county, city or district. Additive zones cannot be defaults. Use canonical state and area associations to narrow the candidates; local boundaries are not inferred from ZIP codes. County, city and district additive zones must require confirmation.

The default collection policy assumes configured active non-confirmation zones are collectible. Set `requires_jurisdiction_confirmation` on any zone whose nexus, registration, destination, product or other eligibility must be established by the application. Supply `confirmed_tax_zone_codes` as a trusted list of applicable confirmation-required codes (an explicit empty list means none), or bind `TaxJurisdictionPolicyInterface` to a server-side policy that selects zone IDs from the owner-scoped address-matched candidates per tax class. Missing required confirmation fails instead of silently collecting or waiving tax. A policy must not accept raw customer flags. Checkout passes server-side addresses, customer identity and currency to the calculator; a custom policy can resolve merchant registration and verified destination using these inputs. Statutory nexus thresholds and address-to-district datasets are not bundled.

A trusted `tax_address` context explicitly selects the legally determined origin or destination instead of ordinary billing/shipping precedence. An explicit zone ID intentionally calculates that zone only. Automatic stacking requires a matching exclusive base zone; it can have no rate if only additive components are collectible. An owned additive code takes precedence over an equivalent global code. Each selected zone independently applies effective rates, shipping rules, country filtering and exemptions. Non-compound rates share the net base; compound rates apply in descending rate priority. All charged zones must agree on price inclusion. The result carries a combined effective percentage and component jurisdiction IDs/codes when layering is present. Configure independent class rates in each zone for product eligibility; no missing rate is inferred from another class.

Illustrative configuration (not statutory US rates): an exclusive state base, an additive county zone, and an additive district zone with confirmation required. For a 100.00 exclusive sale with rates 5%, 1% and 0.5%, the confirmed total is 6.50, with separate component entries. Merchant-specific exemptions can remove one jurisdiction without removing the others.

## Geographic coverage across the Addressing catalog

Run `php artisan tax:install-country --coverage` after seeding Addressing country reference data to list every canonical country and territory with its bundled tax coverage and review date. This does not create zones or rates. `unreviewed` means no bundled baseline is available; it does not mean that the country has no tax. `no-general-consumption-tax` identifies a reviewed absence of general VAT/GST/sales tax, not exemption from customs duties, excise or other taxes. The installer still requires a supported preset or custom system.

The additional national presets cover AL, BA, IS, LI, MD, ME, MK, RS, TR, UA, XK, AM, AZ, GE, KZ, UZ, CN, BD, MN, KE, NG, RW, UG, ZM, MA, TN, CR, PY, NI, BS, BB, BN, HK, QA. See the [national rate comparison](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates) and each country's bundled review sources. China includes 13%, 9% and 6% bands; select the appropriate class per supply. Türkiye includes 20%, 10% and 1% bands. Brunei, Hong Kong and Qatar have an explicit no-general-consumption-tax baseline, not a claim that all transactions are free from tax. Positive national rates are starter bands; reduced eligibility, special regimes, cross-border rules and registration are not automatically determined. Pakistan is covered by the explicit federal goods baseline described below.

Further national baselines include AD, NP, LK, BY, AO, BW, CV, CM, CD, CI, MU, NA, SN, MZ, MG, MR, PG, JM, LB. Iceland and Liechtenstein include authority-reviewed reduced bands. The generic country system has type `Unspecified` rather than `None`; `None` is reserved for a reviewed absence of a general consumption tax. For address-based resolution, an unmatched canonical sourcing address is an error, not an implicit zero rate or a default zone for another jurisdiction. Addressless resolution retains its configured behavior.

### Further national and territorial baselines

Added TD, DO, EC, EG, SV, GQ, SZ, ET, GA, GT, GY, HN, IM, JE, JO, MM, PA, PS, LC, TT, VE, NC, KW, BM, KY, GI, GL, MO, FJ, DZ, MV, RU, IN, plus Pakistan federal goods. See the [PwC national comparison](https://taxsummaries.pwc.com/quick-charts/value-added-tax-vat-rates), [Maldives Inland Revenue Authority](https://www.mira.gov.mv/Pages/View/GST) and individual bundled review sources. India is a combined GST amount baseline, not a CGST/SGST/IGST allocation or invoice compliance implementation. Pakistan's `goods-standard` class is the 18% federal goods rate; provincial and territorial services must be configured separately, and missing non-shipping rates in Pakistan are rejected. Never classify services as goods to obtain a rate. The Addressing catalog does not currently contain IL; no tax preset is shipped for a country absent from that canonical catalog.

### Additional national and territorial reviews

The 30 new systems include AG, BZ, BJ, BF, BI, CG, CK, FO, GD, GG, GH, KG, LY, MW, ML, NE, PW, PR, SC, SL, SR, TG, TO, VC, VU, WS, ZW, BT, TJ, LR. The [Ghana Revenue Authority](https://gra.gov.gh/news/portfolio/notice-to-all-vat-registered-taxpayers/) confirms 15% VAT plus two 2.5% levies on the same taxable base. Ghana (20%), Republic of the Congo (18.9%), and Puerto Rico (11.5% with a selectable 4% designated-services band) are explicitly combined-rate baselines, not component-level invoice or return reporting. Tajikistan transitions from 14% to 13% on 1 January 2027 local time; Liberia transitions from 13% GST to 15% VAT on 1 January 2027 (the system type is generic consumption tax across the transition). Bhutan's 5% GST starter reflects its 2026 regime, not the preceding sales-tax regime. Guernsey has no current GST; reassess its future tax reforms before use. See the bundled source catalog for each baseline. Shipping and price-inclusion flags remain merchant-configurable defaults; exemptions and special product/sector rules require separate review.

### Complex and additional territorial jurisdictions

Added AI, CF, DJ, DM, GM, GN, GW, GP, MQ, RE, PF, KI, NU, NR, KN, MC, CW national/territorial baselines. French overseas departments GP, MQ and RE use 8.5% VAT with a 2.1% reduced rate and a selectable 1.05% special band; eligibility-specific 1.75% rules require separate configuration. No EU cross-border relief is inferred for these territories. Curaçao turnover tax is not a VAT credit regime.

The following systems deliberately install canonical national zones without a universal standard rate: BR, BO, BQ, IQ, TZ, SM, GF, YT, CX, CC, NF. Their coverage is `manual-configuration`; an unconfigured rate throws rather than returning an implicit zero (including shipping when taxable). Iraq includes only the reviewed 10% designated hospitality class. Brazil's 2026 CBS/IBS trial rates are not a complete transaction tax and are not installed as checkout defaults; merchants must configure the applicable federal, state and municipal taxes. Tanzania and Caribbean Netherlands require jurisdiction-specific rates. French Guiana and Mayotte have suspended VAT but other local taxes can apply. Australian external territories are outside the Australian GST territory, not automatically tax-free. See the bundled review references for the legal basis. These zones are not classified as complete rate presets.

Additional reviewed baselines: AX, AW, HT, LS, ST, SX, FK; manual-configuration coverage: TL, SB, GU, VI, SJ, BV, MS, TC. Åland follows Finnish VAT rates for domestic supplies but is outside the EU VAT area; no EU cross-border filter applies. Aruba's 7% is a combined turnover levy. The US Virgin Islands gross receipts tax is not a general customer sales tax; local law generally prohibits separate disclosure of the levy on customer invoices. Do not install a customer-facing rate automatically. Timor-Leste, Solomon Islands and Turks and Caicos include only specific selectable supply bands, not universal rates. The remaining unreviewed Addressing jurisdictions must be configured using verified local rules rather than a generic zero rate.

### Complete canonical catalog registration

All 249 entries in the bundled Addressing country catalog now have an installable national zone or rate baseline. New general-rate/no-general-tax presets: TM, YE, TV, VG, SD. Reviewed manual-only regimes: AF, KM, ER, MH, FM, SO. Remaining entries have `configuration-required` coverage with a null review date and no claimed regulatory sources: they install no rates and require explicit merchant configuration. This is full catalog registration, not full statutory tax coverage. In particular, uninhabited territories do not acquire a fictional zero-tax rate, and the currency code XXX represents no currency, not a payment currency. Sudan's current headline VAT is 17%; local availability and effective applicability must be confirmed before collection. No universal rate is inferred for the Marshall Islands or Micronesia during ongoing reforms.

### Pakistan provincial services

Pakistan now uses canonical Addressing state identities BA, KP, PB, SD and IS. The national `goods-standard` band remains 18%; regional zones repeat that federal goods band so selecting a province does not lose goods tax. Select `services-standard` only for ordinary taxable services in Punjab (16%), Sindh, Khyber Pakhtunkhwa or Balochistan (15%). Islamabad is separately represented by `listed-services-standard` (15% for eligible scheduled services). Missing rates, including services in Azad Jammu and Kashmir or Gilgit-Baltistan, are rejected. Seed the canonical Addressing states before installation. Reduced-rate eligibility, exemptions, withholding and place-of-supply rules remain merchant determinations; use an explicitly verified tax sourcing address. See [PwC](https://taxsummaries.pwc.com/pakistan/corporate/other-taxes) and [2026 provincial comparisons](https://www.fmc-pk.com/knowledge/provincial-sales-tax-services/).

Comoros now includes its 10% consumption tax and separately selectable reduced/special bands. French Saint Martin includes the 4% turnover tax. These are not VAT-credit systems. Seven additional jurisdictions have been researched but deliberately retain manual-configuration coverage: IR, MP, PM, SH, SS, AS, BL. Their local regimes or rate conflicts do not justify a universal checkout rate. Sources are recorded in the bundled review catalog.

### United States state-level baselines

The `state-baseline` tax class covers the 50 states plus Washington, DC, using the [November 1, 2026 Sales Tax Institute table](https://www.salestaxinstitute.com/resources/rates) and [Tax Foundation midyear comparison](https://taxfoundation.org/data/all/state/2026-sales-tax-rates-midyear/). It is not the standard tax class and must be deliberately selected. California 7.25% and Nevada 6.85% include mandatory statewide local components; do not add those components again. Hawaii and New Mexico use business/transaction taxes with distinct legal treatment. Zero state rates do not imply zero local taxes (particularly Alaska). DC includes the scheduled October 2027 transition to 7%. Other future transitions and special rates require separate review. Rates are not nexus decisions, local-rate determinations or filing rules. No default national rate or guessed local rate is installed. Missing state identity for this explicit class is rejected. Cuba has selectable 10% eligible retail sales/services and 5% designated telecommunications turnover bands, not a universal consumer rate. Six additional territorial regimes have source records, retaining manual-only coverage because customs/territorial scope does not establish a universal checkout rate.

### Regional Tanzania and Caribbean Netherlands

Tanzania's 31 canonical regions use mainland 18% VAT or Zanzibar 15% VAT; five Zanzibar regions include an explicit 18% `listed-services` class for eligible banking, postal, telecommunications, insurance and digital services. There is no national rate when the region is missing. The conditional mainland 16% electronic-payment rate is not shipped because implementation is on hold pending the relevant notice. Sources: [Tanzania VAT Act](https://africanlii.org/en/akn/tz/act/2014/5/eng%402026-07-01), [Zanzibar Revenue Authority](https://www.zanrevenue.org/tax/value-added-tax-vat), and [PwC](https://taxsummaries.pwc.com/tanzania).

Caribbean Netherlands uses three Addressing island state IDs. Bonaire has eligible goods/import 8%, services 6% and insurance 7%; Saba and Sint Eustatius use 6%, 4% and 5% respectively. Passenger-car and qualifying zero-emission classes are separately selectable. These ABB taxes are not a universal retail VAT; the merchant must verify supplier/supply eligibility, customs base and exemptions before selecting a class. See the [official island ABB table](https://english.belastingdienst-cn.nl/topics/tax-business/algemene-bestedingsbelasting---businesses/abb-rates). Both countries require canonical regional sourcing and a configured rate.

US standard calculations now require an explicit merchant rate for the selected base zone; an intentionally configured zero rate remains valid. The opt-in state-baseline class does not establish nexus or the complete local rate.

All 249 canonical jurisdictions now have source-backed **scope reviews**. The final seven AQ, IO, KP, GS, SY, UM and EH remain manual-only; sources establish legal/territorial scope, not a verified universal rate. Syria's reform remains uncertain; no automatic rate is installed. Antarctic and disputed territorial status do not imply tax exemption. North Korea's old foreign-invested business legislation is not evidence of a current general consumer tax rate. Regulatory scope review is distinct from statutory rate or compliance certification. Local verification remains mandatory in all manual jurisdictions.

### India component GST

The previous combined India GST rate is replaced by explicit `intra-state-standard`, `intra-ut-standard` and `inter-state-standard` classes; corresponding `-reduced` and `-demerit` classes represent 5% and 40% bands for eligible supplies. Ordinary domestic supplies require the trusted server to set `india_domestic_supply_confirmed: true`, `supplier_tax_address` and `tax_address` (the legally determined place of supply). The package resolves both addresses through canonical Addressing states and rejects the wrong class or missing/malformed tax components. Intra-state GST is CGST + SGST, intra-UT GST is CGST + UTGST where applicable, and inter-state GST is IGST. Delhi, Puducherry and Jammu and Kashmir follow the state GST component rather than UTGST. The standard class deliberately has no default Indian rate; shipping requires an explicit supply-specific shipping_tax_class. This is not a place-of-supply legal determination or SEZ/import/export implementation, and the merchant must select the correct product band. Sources: [current GST rate structure](https://www.pib.gov.in/PressNoteDetails.aspx?ModuleId=3&NoteId=160401&lang=1&reg=3), [CBIC GST FAQ](https://cbic-gst.gov.in/hindi/sectoral-faq.html), [UTGST Act](https://www.indiacode.nic.in/bitstream/123456789/2252/1/A2017_14.pdf).

### Trusted checkout supply integration

Checkout exposes `CheckoutTaxContextResolver`, bound to a default empty resolver. Host applications bind their own server-side implementation to resolve legal place of supply, supplier location, eligibility, and `shipping_tax_class` independently for each stable line ID and for shipping (null line ID). The adapter never imports those assertions from client cart attributes, shipping data, or arbitrary session metadata. Checkout-owned currency, customer identity, owner scope, calculation time and memo are protected from resolver overrides. For Indian domestic shipping, select the appropriate intra-state, intra-UT or inter-state supply class after determining the legally applicable shipping treatment. Generic shipping without a configured standard rate remains fail-closed. The extension also supports the existing EU relief and Malaysian designated-area eligibility flags without accepting untrusted input.

### Brazil and Bolivia transition notes

[Receita Federal's October 2026 guidance](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/janeiro/fazenda-receita-e-serpro-lancam-reforma-tributaria-do-consumo-em-cerimonia-em-brasilia) confirms the 2026 informational CBS 0.9% and IBS 0.1% amounts and conditional collection waiver. They must not be added to ordinary checkout totals as general rates. Brazil remains merchant-configured for ICMS, ISS, IPI and applicable federal taxes; the 2027 regime requires enacted rates and registration-specific treatment. Bolivia's Law 1733 reform and implementation date need confirmation before switching from the gross-inclusive tax base to net-exclusive 13%; a single rounded effective rate would be inaccurate. No speculative effective dates or tax amounts are installed.

### Bolivia statutory gross and net VAT bases

Bolivia now ships the 13% statutory rate. The trusted application must set `bolivia_vat_basis` to `gross` for the existing gross-consideration regime or `net` after confirming the Law 1733 implementing decree. For gross-inclusive 100.00 the tax is 13.00; for a net-exclusive 87.00 the tax is also 13.00. Gross-base tax is calculated directly, never using an approximated 14.94% rate. The net regime requires `bolivia_net_vat_effective_from` as a date-time, and the tax instant must be on or after that date. No statutory commencement is assumed: November 2026 RND 102600000045 extended pilot testing until the implementing decree. Gross-base breakdowns mark `tax_base: gross`; the reported statutory rate remains 13%. Compound or multiple gross-based components are rejected. See the [official law](https://gacetaoficialdebolivia.gob.bo/normas/verGratis_gob/281228) and [SIN resolutions](https://www.impuestos.gob.bo/index.php/rnd-2026/). The host remains responsible for confirming the applicable regime, exemptions, and tax base.

Checkout's trusted supply context resolver may also provide `tax_class` for each line, allowing one product tax classification to be mapped to the applicable transaction-specific component class without hard-coding supply geography in the product record. A resolver-supplied class must be a nonempty string; the raw class is not copied into the calculation context.
