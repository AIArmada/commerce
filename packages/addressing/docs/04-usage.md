---
title: Usage
---

# Usage

## AddressData — Canonical Value Object

```php
use AIArmada\Addressing\Data\AddressData;

$address = AddressData::from([
    'line1' => '123 Jalan Ampang',
    'city' => 'Kuala Lumpur',
    'state' => 'Wilayah Persekutuan',
    'postcode' => '50450',
    'country' => 'Malaysia',
    'countryCode' => 'MY',
]);
```

Aliases accepted by `AddressData::from()`:

| Input | Maps to |
|-------|---------|
| `address_line_1` | `line1` |
| `address_line_2` | `line2` |
| `street_address` | `line1` |
| `shipping_street_address` | `line1` |
| `postal_code` | `postcode` |
| `zip_code` | `postcode` |
| `postCode` | `postcode` |
| `country_code` | `countryCode` |
| `country_id` / `countryId` | `countryId` |
| `state_id` / `stateId` | `stateId` |
| `city_id` / `cityId` | `cityId` |

Geographic values use the canonical `latitude`, `longitude`, and
`googlePlaceId`/`google_place_id` fields. The removed `lat`, `lng`, and
`lon` aliases are intentionally not normalized.

## Seed Country Data

```php
use AIArmada\Addressing\Contracts\CountryDatasetSeeder;

app(CountryDatasetSeeder::class)->execute();
// ['created' => 249, 'updated' => 0, 'skipped' => 0]
```

Or via CLI:

```bash
php artisan db:seed --class="AIArmada\Addressing\Database\Seeders\AddressCountrySeeder"
```

## States and Cities

First-class geography models sit beside free-text address fields:

```php
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;

$state = State::query()->where('code', '10')->first(); // Selangor
$city = City::query()->where('country_id', $state->country_id)->where('name', 'Shah Alam')->first();

$address = Address::query()->create([
    'line1' => '123 Jalan Ampang',
    'city' => $city->name,
    'state' => $state->name,
    'state_id' => $state->id,
    'city_id' => $city->id,
    'postcode' => '40000',
    'country_code' => 'MY',
]);

$address->state; // State model
$address->city;  // City model
$state->cities;  // HasMany cities when this country uses a state relationship
```

`City::state()` may be null. Use the selected country's address profile to decide whether the UI should ask for a state, province, prefecture, county, municipality, or no parent region.

`AddressNormalizer` treats reference IDs as authoritative. When only
country/state/city names or codes are supplied, it resolves matching reference
rows and returns their IDs and canonical names. Explicit IDs are validated for
existence and country/state consistency; no database foreign-key constraint is
added.

When a reference ID is present, its persisted name and country relationship
win over conflicting free-text fields. If an explicit reference ID cannot be
resolved, normalization throws instead of preserving a stale ID.

Deleting a `State` nulls live `addresses.state_id` and `cities.state_id`
pointers cross-owner (free-text `state`/`city` and snapshots are preserved)
and clears `address_area_state_links`, then prunes only area assignments that
no longer validate without the state. Deleting a `City` nulls
`addresses.city_id` the same way. Both deletes run in a transaction with no
database cascades. Provider state retirement runs through the `CountryStateSeeder`
contract with `CountryStateSeedData::retiredCodes` so it invokes the same
integrity rules instead of bulk deletes that bypass model events. A vetoed
model deletion rolls back the reference cleanup as well.

State selectors should offer only provider state-kind roots so every option
resolves to an area parent. Use the core seam instead of hardcoding country
lists:

```php
use AIArmada\Addressing\Support\CountryAddressProfileResolver;

$resolver = app(CountryAddressProfileResolver::class);

// Null when no filtering applies (provider-less countries fall back to all
// states); otherwise the mapped codes, e.g. 4 nations for GB, 10 counties
// for LT. Lower-tier rows stay in the database for City references.
$codes = $resolver->stateSelectionCodes('GB');

// ModelResolver-aware query scoped to the country and, when applicable,
// to those codes.
$options = $resolver->stateOptionsQuery('GB')?->pluck('name', 'id')->all() ?? [];
```

### Seed Malaysia geography

```php
use AIArmada\Addressing\Contracts\CountryGeographySeeder;

// After AddressingSeeder
app(CountryGeographySeeder::class)->execute('MY');
```

This uses the bundled Malaysia country provider. Other country providers can define different address structures without changing `State`, `City`, or `AddressArea` core tables.

Malaysia exposes one first-level region type whose values are either a state or a federal territory. The provider then exposes two separate hierarchies: administrative/land geography (`region → district / division / jajahan → mukim / subdistrict / bandar / pekan`) first, then postal/address geography (`region → locality / precinct / kampung`) as the secondary delivery overlay. A federal territory is never wrapped in a duplicate postal-town node.

### Seed Singapore geography

```php
use AIArmada\Addressing\Contracts\CountryGeographySeeder;

// After AddressingSeeder
app(CountryGeographySeeder::class)->execute('SG');
```

Singapore exposes two separate hierarchies: postal/delivery geography (`postal district → postal sector`, 28 districts and 81 sectors) and administrative/planning geography (`planning region → planning area`, 5 URA regions and 55 planning areas). The five `State` rows are the ISO 3166-2 community development council districts; they link to matching district areas but are not roots of either hierarchy, because CDC boundaries do not nest inside URA or postal boundaries.

### Seed Indonesia geography

```php
use AIArmada\Addressing\Contracts\CountryGeographySeeder;

// After AddressingSeeder
app(CountryGeographySeeder::class)->execute('ID');
```

Indonesia exposes one administrative hierarchy: `province → regency / city → district → village` (38 provinces, 514 regencies and cities, 7,285 districts, plus 83,762 opt-in villages). Provinces are the ISO 3166-2 states, so the first level resolves through the selected `State`; regencies, districts, and (when seeded) villages are directly assignable. Villages are opt-in via `addressing.geography.indonesia.villages`; postcodes are intentionally not bundled; see `05-country-data.md`.

### Seed Brunei geography

```php
use AIArmada\Addressing\Contracts\CountryGeographySeeder;

// After AddressingSeeder
app(CountryGeographySeeder::class)->execute('BN');
```

Brunei exposes one administrative hierarchy: `district → mukim` (4 districts, 39 mukims). Districts are the ISO 3166-2 states, so the first level resolves through the selected `State` and only mukims are directly assignable. Villages and postcodes are intentionally not bundled; see `05-country-data.md`.

### Seed Gulf geography

```php
use AIArmada\Addressing\Contracts\CountryGeographySeeder;

// After AddressingSeeder; repeat per country.
app(CountryGeographySeeder::class)->execute('BH');
```

Bahrain (4 governorates) and the UAE (7 emirates) each expose a
single-level administrative hierarchy whose values are the ISO 3166-2
states. The first level resolves through the selected `State`, so
there are no assignable area roles. Qatar exposes `municipality →
zone` (8 municipalities, 90 zones) via `execute('QA')`: only
municipalities link to states, and zones are assignable through the
`zone` role with their municipality selected first. Kuwait exposes
`governorate → area` (6 governorates, 135 areas) via `execute('KW')`:
only governorates link to states, and areas are assignable through
the `area` role with their governorate selected first. Qatar and the
UAE have no postcode system; their formatters stack street lines,
city, and country. Oman exposes
`governorate → wilayat` (11 governorates, 63 wilayats) via
`execute('OM')`: only governorates link to states, and wilayats are
assignable through the `wilayat` role with their governorate selected
first.

### Seed Levant and North Africa geography

Saudi Arabia exposes `region → governorate` (13 regions, 139
governorates) via `execute('SA')`: only regions link to states, and
governorates are assignable through the `governorate` role with their
region selected first. Egypt exposes `governorate → district` (27
governorates, 365 districts) via `execute('EG')`: only governorates
link to states, and districts are assignable through the `district`
role with their governorate selected first. Jordan exposes `governorate
→ liwa` (12 governorates, 51 liwa) via `execute('JO')`: only
governorates link to states, and liwa are assignable through the
`liwa` role with their governorate selected first. Morocco exposes `region → province / prefecture`
(12 regions, 62 provinces, 13 prefectures) via `execute('MA')`: only
regions link to states, and provinces/prefectures are assignable
through the `province` role with their region selected first.

### Seed South Asia and Türkiye geography

India exposes `state → district` (28 states + 8 union territories,
786 districts) via `execute('IN')`: only states and union territories
link to states, and districts are assignable through the `district`
role with their state selected first. Türkiye exposes `province →
district` (81 provinces, 973 districts) via `execute('TR')`: only
provinces link to states, and districts are assignable through the
`district` role with their province selected first. Pakistan
exposes `province / territory → district` (7 states, 178 districts)
via `execute('PK')`: only provinces/territories link to states, and
districts are assignable through the `district` role with their
province selected first. Bangladesh exposes `division → district`
(8 divisions, 64 districts) via `execute('BD')`: only divisions link
to states, and districts are assignable through the `district` role
with their division selected first. Lower levels (Pakistani tehsils and Bangladeshi upazilas) are
intentionally not bundled.

### Seed British and South African geography

The UK exposes `nation → county` (4 nations, 113 counties, council
areas, county boroughs, and districts) via `execute('GB')`: only
nations link to states, and second-level areas are assignable through
the `county` role with their nation selected first; the 221 ISO
subdivisions stay global `State` rows and are not imported as areas.
South Africa exposes `province → municipality` (9 provinces, 44
district municipalities + 8 metropolitan municipalities) via
`execute('ZA')`: only provinces link to states, and municipalities are
assignable through the `municipality` role with their province selected
first. Both formatters omit the county/province line
when a postcode is present, per the UPU rule.

### Seed East Asia geography

China exposes `province → prefecture` (33 provincial-level divisions:
22 provinces, 5 autonomous regions, 4 municipalities, Hong Kong, Macao;
333 prefectures: 293 prefecture cities, 30 autonomous prefectures, 7
prefectures, 3 leagues) via `execute('CN')`: only provinces link to
states, and prefectures are assignable through the `prefecture` role
with their province selected first; Taiwan is its own country, not a CN
area. Japan
exposes `prefecture → municipality` (47 prefectures, 1,747
municipalities) via `execute('JP')`: only prefectures link to
states, and municipalities are assignable through the `municipality`
role with their prefecture selected first. The Chinese formatter prints `{postcode} {province}`;
the Japanese formatter prints `{city}, {prefecture}` with the
`NNN-NNNN` postcode below.

### Seed European geography

Germany exposes `state → district` (16 Länder, 401 districts) via
`execute('DE')`, France exposes `region → department` (18 regions, 102
departments) via `execute('FR')`, Italy exposes `region → province`
(20 regions, 82 provinces + 15 metropolitan cities + 6 free municipal
consortiums + 4 decentralization entities + 2 autonomous provinces) via
`execute('IT')`, Poland exposes `voivodeship → county` (16
voivodeships, 314 land counties + 66 city counties) via `execute('PL')`,
and the Netherlands exposes `province → municipality` (12 provinces,
342 municipalities) via `execute('NL')`: in each, only the first level
links to states, and second-level areas are assignable once the parent
is selected (roles are listed in the [provider coverage registry](14-provider-coverage.md);
see `05-country-data.md` for per-country scope notes). Spain exposes 19 communities/cities → 50
provinces via `execute('ES')`, with provinces assignable through the
`province` role. The Italian formatter takes the province abbreviation
from the optional `province_code` address component.

### Seed United States geography

`execute('US')` imports 50 states, the District of Columbia, and 5
inhabited territories, plus 3,143 counties and county equivalents
assignable through the `county` role with their state selected first.
Military postal regions (`AA`/`AE`/`AP`) and
the Minor Outlying Islands are intentionally not areas. The formatter
renders `{locality} {ST} {ZIP}` per USPS Publication 28, resolving
full state names to abbreviations.

### Seed Russian geography

`execute('RU')` imports the 83 ISO federal subjects (46 oblasts, 21
republics, 9 krais, 4 okrugs, 2 federal cities, 1 autonomous oblast).
Crimea, Sevastopol, and the territories claimed in 2022 are not
ISO-recognized and are absent. The formatter keeps the country last,
per the UPU IB recommendation, deviating from domestic Russian layout.

### Seed African geography, second batch

Ethiopia exposes `region → zone` (14 regions/cities, 118 zones + 9
woredas) via `execute('ET')`, DR Congo exposes `province → territory`
(26 provinces, 145 territories) via `execute('CD')`, Tanzania exposes
`region → district` (31 regions, 193 districts) via `execute('TZ')`,
Kenya exposes `county → constituency` (47 counties, 290 constituencies)
via `execute('KE')`, Sudan exposes `state → district` (18 states, 188
districts) via `execute('SD')`, and Uganda exposes `region → district`
(4 regions, 135 districts + 11 cities) via `execute('UG')`: in each,
only the first level links to states, and second-level areas are
assignable once the parent is selected (roles are listed in the
[provider coverage registry](14-provider-coverage.md)). Nigeria exposes `state → lga` (36 states + FCT,
768 LGAs + 6 FCT area councils) via `execute('NG')`: only states link
to states, and LGAs are assignable through the `lga` role with their
state selected first. Algeria exposes `wilaya → daira` (69 wilayas,
548 dairas) via `execute('DZ')`: only wilayas link to states, and
dairas are assignable through the `daira` role with their wilaya
selected first. Ethiopia's dissolved SNNPR
(`SN`) is deleted on seed.

### Seed Americas geography

Argentina exposes `province → department` (23 provinces + CABA, 379
departments + 135 partidos + 15 comunas) via `execute('AR')`, Colombia
exposes `department → municipality` (32 departments + Bogotá D.C.,
1,101 municipalities + 20 Bogotá localities + 19 non-municipalized
areas) via `execute('CO')`, and Peru exposes `region → province` (25
regions + Lima municipality, 196 provinces) via `execute('PE')`: in
each, only the first level links to states, and second-level areas are
assignable once the parent is selected (roles are listed in the
[provider coverage registry](14-provider-coverage.md)). Brazil exposes `state → municipality` (26 states +
DF, 5,571 municipalities) via `execute('BR')`, Mexico exposes `state
→ municipality` (32 entities, 2,479 municipalities) via
`execute('MX')`, and Canada exposes `province → municipality` (10
provinces + 3 territories, 5,028 census subdivisions) via
`execute('CA')`: in each, only the first level links to states, and
municipalities are assignable through the `municipality` role with
their state selected first. Brazil, Mexico, Canada, and Australia
resolve
state names to abbreviations in the formatter
(`{locality} - {ST}`, `{postcode} {locality}, {abbrev}`,
`{locality} {PR} {postcode}`).

### Seed Asia-Pacific geography, second batch

Australia exposes `state → LGA` (6 states + 2 territories, 537
local government areas) via `execute('AU')`: only states link to
states, and LGAs are assignable through the `lga` role with their
state selected first. Vietnam exposes `province → commune`
(34 provinces/municipalities, 3,321 communes/wards/special
zones) via `execute('VN')`, and the Philippines exposes
`province → municipality → barangay` (82 provinces + NCR,
1,656 municipalities/cities, 42,011 barangays) via
`execute('PH')`: only the first level links to states, and
lower areas are assignable once the parent is selected (roles
are listed in the [provider coverage registry](14-provider-coverage.md)).
Thailand exposes
`province → amphoe` (76 provinces + Bangkok + Pattaya, 878 amphoe + 50
khet) via `execute('TH')`, South Korea exposes
`division → city / county / district` (17 divisions, 77 cities + 82
counties + 69 districts) via `execute('KR')`, Ukraine exposes
`oblast → raion` (24 oblasts + Kyiv + Sevastopol + Crimea, 136 raions)
via `execute('UA')`, and Taiwan exposes `division → district` (22
divisions: 6 special municipalities + 3 cities + 13 counties; 368
townships, cities, and districts) via `execute('TW')`: in each, only
the first level links to states, and second-level areas are assignable
once the parent is selected (roles are listed in the [provider coverage registry](14-provider-coverage.md)).
The Philippines keeps 16 of its 17 regions as global states
(NCR ships as a pseudo-province area). Australia's formatter uses
double-spaced `{locality}  {ST}  {postcode}`.

### Seed ASEAN remainder geography

Cambodia exposes `province → district` (24 provinces + Phnom Penh, 163
districts + 33 municipalities + 14 Phnom Penh sections) via
`execute('KH')`, Laos exposes `province → district` (17 provinces +
Vientiane Prefecture, 148 districts) via `execute('LA')`, and
Timor-Leste exposes `municipality → administrative post` (14
first-level areas, 67 administrative posts) via `execute('TL')`,
completing ASEAN at 11 members: in each, only the first level links to
states, and second-level areas are assignable once the parent is
selected (roles are listed in the [provider coverage registry](14-provider-coverage.md)).
Cambodia seeds the
official `Preah Sihanouk` with `Sihanoukville` aliased; Timor-Leste
seeds Atauro under provisional code `AT`. The formatters print
`{province} {postcode}` (KH, 6-digit), `{postcode} {locality}` (LA,
5-digit), and `{locality} {postcode}` (TL, `TL` + 5 digits).

### Seed Asia remainder geography

Armenia (10 regions + Yerevan), Azerbaijan (66 districts + 11
municipalities + Nakhchivan AR), Bhutan (20 dzongkhags), Cyprus (6 districts + 752 postal
localities), Georgia (9 regions + 2 ARs + Tbilisi), Hong Kong (18
districts), Iran (31 provinces), Kazakhstan (17
regions + 3 cities), Kyrgyzstan (7 regions + 2 cities), Lebanon (9
governorates), Maldives (18 atolls + 5 cities), Mongolia (21 aimags +
Ulaanbaatar), Nepal (7 provinces), North Korea (9 provinces + 4
cities), Palestine (16 governorates), Syria (14 provinces),
Tajikistan (5 divisions), Turkmenistan (5 regions + Ashgabat), and
Yemen (21 governorates +
Amanat Al Asimah) each seed with `execute()` and their ISO code,
completing Asia coverage alongside the earlier batches; see the
[provider coverage registry](14-provider-coverage.md) for per-country
depth, counts, and roles. Sri Lanka exposes `province → district` (9
provinces, 25 districts) via `execute('LK')`: only provinces link to
states, and districts are assignable through the `district` role with
their province selected first. Hong Kong, North Korea, Syria, and
Yemen have no postcode system; their formatters print any supplied
code on its own line.

### Seed Africa remainder geography

Benin (12 departments), Botswana (10 districts + 2 cities + 5
towns), Burkina Faso (17 regions + 47 provinces), Burundi (5
provinces), Cape Verde (22 municipalities + 2 island groups), Central
African Republic (18 prefectures + 2 economic prefectures), Chad (23
provinces), Comoros (3 islands), Congo (15 departments), Ivory Coast
(12 districts + 2 autonomous districts), Djibouti (5 regions +
Djibouti City), Equatorial Guinea (2 regions + 8 provinces),
Eritrea (6 regions), Gabon (9 provinces), Gambia (5 divisions +
Banjul), Guinea (7 regions + Conakry + 33 prefectures),
Guinea-Bissau (3 provinces + 8 regions + Bissau sector), Lesotho (10
districts), Liberia (15 counties), Libya (22 popularates), Malawi (3
regions + 28 districts), Mali (19 regions + Bamako), Mauritania
(15 regions), Mauritius (9 districts + 3 dependencies), Namibia (14
regions), Niger (7 regions + Niamey), Rwanda (4 provinces + Kigali),
Sao Tome and Principe (6 districts + Príncipe AR), Senegal (14
regions), Seychelles (27 districts), Sierra Leone (4 provinces +
Western Area), Somalia (18 regions), South Sudan (10 states),
Eswatini (4 regions), Togo (5 regions), Tunisia (24 governorates),
Zambia (10 provinces), and Zimbabwe (10 provinces) each seed with
`execute()` and their ISO code, completing Africa coverage alongside
the earlier batches; see the [provider coverage registry](14-provider-coverage.md)
for per-country depth, counts, and roles. Most of
the batch has no postcode system; those formatters print any supplied
code on its own line.

### Seed Europe remainder geography

Albania (12 counties), Andorra (7 parishes), Austria (9 states),
Belarus (6 oblasts + Minsk), Belgium (3 regions + 10 provinces),
Bosnia and Herzegovina (2 entities + Brčko District),
Bulgaria (28 districts), Croatia (20 counties + City of Zagreb),
Czech Republic (13
regions + 76 districts + Prague), Denmark (5 regions), Estonia
(15 counties + 78 municipalities), Finland (18 regions), Greece
(13 regions + Mount Athos), Hungary (19 counties + 23
county-rights cities + Budapest), Iceland (8 regions + 61
municipalities), Ireland (4 provinces + 26 counties),
Kosovo (7 districts), Latvia (35 municipalities + 7 state cities),
Liechtenstein (11 communes), Lithuania (10 counties + 60
municipalities), Luxembourg (12 cantons), Malta (68 local
councils), Moldova (32 districts + 3 cities + 2 units), Monaco (17
quarters), Montenegro (25 municipalities), North Macedonia (80
municipalities), Norway (15 counties + Svalbard/Jan Mayen), Portugal
(18 districts + Azores/Madeira), Romania (41 departments +
Bucharest), San Marino (9 municipalities), Serbia (29 districts + 2
provinces + Belgrade), Slovakia (8 regions), Slovenia (200
municipalities + 12 urban municipalities), Sweden (21 counties),
Switzerland (26 cantons), Aland (16 municipalities), Faroe Islands (6
regions), Guernsey (12 parishes), Jersey (12 parishes), and Isle of
Man (6 sheadings) each seed with `execute()` and their ISO code,
completing Europe coverage alongside the earlier batches; see the
[provider coverage registry](14-provider-coverage.md) for per-country
depth, counts, and roles. Every country in the batch has a
postcode system.

### Seed Africa, Central Asia, and Middle East geography

Ghana (16 regions), Angola (21 provinces), Cameroon (10 regions),
Madagascar (6 provinces + 24 regions + 114 districts), Afghanistan (34 provinces), Mozambique (10
provinces + Maputo City), Myanmar (7 regions + 7 states +
Naypyidaw), and Iraq (19 governorates) each seed via `execute('GH')`,
`execute('AO')`, `execute('CM')`, `execute('MG')`, `execute('AF')`,
`execute('MZ')`, `execute('MM')`, and `execute('IQ')`; see the
[provider coverage registry](14-provider-coverage.md) for per-country
depth, counts, and roles. Uzbekistan exposes `region → tuman` (12 regions
+ Karakalpakstan + Tashkent City, 175 tumanlar + 31
regional-subordination cities) via `execute('UZ')`: only regions link
to states, and tumanlar are assignable through the `tuman` role with
their region selected first. Iraq deletes non-governorate `KR` rows on seed;
Angola's 2024 split (operational December 2024) and Madagascar's codeless regions
are documented in `05-country-data.md`. Angola and Cameroon have no
postcode system.

### Resolve Singapore postcodes

```php
use AIArmada\Addressing\Contracts\SingaporePostalCodeResolver;

// Requires ONEMAP_EMAIL and ONEMAP_PASSWORD; seed SG geographies first.
$result = app(SingaporePostalCodeResolver::class)->execute(['569933', '999999']);

$result->resolved; // ['569933']
$result->invalid;  // ['999999']
```

Postcodes already stored in `postal_codes` are served from the database
without an API call. Missing postcodes are looked up on OneMap, persisted
with their canonical address and coordinates, and linked to their postal
sector. Malformed codes and codes OneMap does not know are reported as
invalid; transport and authentication failures throw instead of returning
partial data.

## Exporting reference data for offline review

Create a private NDJSON snapshot of the installed global reference data, then
compare it with another snapshot without connecting to that database:

```bash
php artisan address:reference:export --output=/secure/review/addressing.ndjson
php artisan address:reference:export --output=/secure/review/malaysia.ndjson --country=MY
php artisan address:reference:export --output=/secure/review/revision.ndjson --seed-revision=address-data-2026-10
php artisan address:reference:compare /secure/review/before.ndjson /secure/review/after.ndjson
```

The exporter includes countries, states, cities, areas, alternate names,
roles, typed area relationships, state links, postcodes, postcode coverage,
country currencies, and country timezones. Each type has a fixed field
allowlist. Addresses, attachments, snapshots, resolution gaps, physical UUIDs,
timestamps, area slugs, and arbitrary metadata or provider payloads are not
exported. Foreign references use stable country, state, area, postcode,
currency, and timezone identities.

Exports use schema `aiarmada.addressing.reference-export` version 1. They are
written atomically with private file permissions and a repeatable-read,
read-only PostgreSQL snapshot. External sort runs keep memory and open file
handles bounded for large geography sets. `--seed-revision` is an operator
attestation: supply it only when the revision actually seeded into that
database is known. The exporter never infers seeded data from the installed
Composer package version.

Comparison validates the schema, identity shape, ordering, per-record hashes,
counts, and whole-file digest. It reports added, changed, missing, unchanged,
and out-of-scope rows (`scope_unknown`). Headers identify configured providers
and the relevant city, postcode, and Indonesia village seed policies. A
country omitted from one export or an applicable seed-policy difference is
unknown coverage, not evidence that its records were deleted. Every missing
row means only that it was absent from the installed-data observation.
Duplicate or ambiguous identities make an export invalid. All differences
are review proposals; maintainers verify geographic evidence, edit the source
CSV or provider data, run its tests, and submit a reviewed change. Comparison
never updates application data or package sources.

## Search Areas

~~~php
use AIArmada\Addressing\Contracts\AddressAreaSearch;

$areas = app(AddressAreaSearch::class)->execute(
    query: 'KL',
    countryCode: 'MY',
);
~~~

Search supports canonical names, aliases, place type, address role, parent
area and postcode filters. It queries the configured `addressing.models.area`
subclass through `ModelResolver`, so custom global scopes apply. Results are a list of immutable `AddressAreaMatchData` values; use `id` to select an area and `name` to display it.

For incomplete external place-provider results, use the package hierarchy
resolver to locate a named area below a known state root and recover its typed
ancestor. The resolver is provider-agnostic and only considers active
candidates; integrations remain responsible for translating provider
components into the canonical area types and roles.

~~~php
use AIArmada\Addressing\Features\Geography\Support\AddressAreaHierarchyResolver;

$subdivision = app(AddressAreaHierarchyResolver::class)->resolveWithinHierarchy(
    name: 'Shah Alam',
    countryId: $country->id,
    hierarchyRootId: $selangorArea->id,
    hierarchyType: 'administrative',
    types: ['city', 'municipality', 'mukim', 'subdistrict'],
);

$district = app(AddressAreaHierarchyResolver::class)->ancestorOfTypes(
    area: $subdivision,
    types: ['district', 'minor_district'],
    hierarchyType: 'administrative',
);

$allAncestors = app(AddressAreaHierarchyResolver::class)->ancestorsOf(
    area: $subdivision,
    hierarchyType: 'administrative',
);
// Nearest first: district, state, ... for this provider's hierarchy.
~~~

Relation existence works on the `ancestors()` and `relatedAreas()`
self-links (`whereHas`, `has`, `withCount`, `doesntHave`), but
`AddressArea::whereAncestorLink()` stays the right filter for containment:
it defaults to the `contains` relationship type and applies validity dates,
while raw relation existence matches any link type with no date filtering
and requires the linked area row to exist. (`whereAncestorLinkMissing()`
instead rejects any incoming link row regardless of type or dates, so it is
not the complement of a live-link check.) Use the scopes for hierarchy
questions, the relations for graph questions.

For admin or audit views that need to inspect each stored link separately,
`AddressArea` also exposes `incomingAreaRelationships()` and
`outgoingAreaRelationships()` as `HasMany` relations to the typed edge rows,
and `postalCodeCoverage()` as a `HasMany` relation to coverage rows. These
preserve each edge's own ID, type, hierarchy, dates, and source; coverage rows
also retain their own source ID and primary flag. The existing `relatedAreas()`
`BelongsToMany` relation remains available for traversing related area models.

```php
$incoming = $area->incomingAreaRelationships()->with('parent')->get();
$outgoing = $area->outgoingAreaRelationships()->with('child')->get();
$coverage = $area->postalCodeCoverage()->with('postalCode')->get();
```

## Resolution gaps

External sources (place pickers, geocoders, imports) return names that do not
always match a shipped area name or alias: `Jakarta Pusat` vs `Kota Jakarta
Pusat`, `West Java` vs `Jawa Barat`. Log every attempted-but-unmatched value
so the naming gap is visible instead of silently degrading to a partial match.

~~~php
use AIArmada\Addressing\Contracts\ResolutionGapReporter;

$gapId = app(ResolutionGapReporter::class)->report(
    source: 'google-picker',
    countryCode: 'ID',
    role: 'regency',
    value: 'Jakarta Pusat',
    reason: 'unmatched', // or 'ambiguous' when several areas could match
    context: ['place_id' => 'ChIJ...', 'attempted' => ['Jakarta Pusat']],
);
~~~

Reporting returns the persisted gap ID. Logging upserts on `(owner, source, country_code, role, normalized)`: repeats
bump `hits` and refresh the `context` sample instead of duplicating rows.
Each owner curates their own gap stream; callers without a resolved owner
(public widgets, import probes) land as global rows inside explicit global
context so audit tooling still sees them. The area search action is a
built-in producer: unfiltered misses with a country and a 3+ character query
log automatically under `source: search` (filter-scoped searches carry their
own narrowing intent, so misses there are not corpus gaps). Normalization is
minimal (lowercase + collapsed whitespace); provider-specific translation
stays in the integration. Use the `state` role for state-level misses.

A package admin matches open gaps to the correct area (Filament adapter or
action below). Matching creates a `manual` alias, so geography reseeds
preserve it — only provider-sourced names are refreshed on reseed. Gaps never
auto-fill: a failed match cannot know *which* area the string maps to.

~~~php
use AIArmada\Addressing\Contracts\ResolutionGapCuration;

app(ResolutionGapCuration::class)->match((string) $gap->getKey(), (string) $area->getKey(), actor: $admin->email);

// Junk values can be ignored; ignored gaps stay terminal on recurrence.
app(ResolutionGapCuration::class)->ignore((string) $gap->getKey());
~~~

Matching refuses `ambiguous` gaps (they need data cleanup, not another alias),
`state`-role gaps (states have no alias table — fix the integration prefix
rules or rename the provider state), cross-country areas, areas that miss the
role's profile type/level, and values that already resolve to a different area.
Recurrence of a `matched` gap reopens it to `open` as a regression signal.

Report the most-hit gaps and the promotion backlog:

~~~bash
php artisan address:resolution-gaps --country=ID --days=30 --reason=unmatched --status=open --limit=20
~~~

The report is privileged ops curation: it consolidates gaps across every
owner (plus global rows) in one view. The Filament resource instead shows
the current owner plus global rows. `ExportResolutionGapAliasesAction`
likewise runs inside the caller's owner scope; only the CLI commands pass
`allOwners: true` to promote aliases curated by any owner.

Periodically promote admin-matched aliases back into providers so fresh
installs seed complete data. The export emits copy-paste-ready `areaNames()`
entries grouped per provider file; the paste stays human as the quality gate.
After a reseed lands the provider rows, `--prune` deletes `manual` aliases
exactly duplicated by a provider-sourced pair.

~~~bash
php artisan address:export-gap-aliases --country=ID
php artisan address:export-gap-aliases --country=ID --prune
~~~

## Address area assignments

~~~php
use AIArmada\Addressing\Contracts\AddressAssignmentWriter;

app(AddressAssignmentWriter::class)->execute(
    addressId: (string) $address->getKey(),
    assignments: [
        'postal_locality' => $bangsar->id,
    ],
    stateId: $address->state_id,
);
~~~

Assignment sync is authoritative: pass the complete current role map. Passing an empty map removes all area assignments from the address. Each selected area is checked against the country profile and its typed containment hierarchy.

Only area-kind roles are accepted as assignment keys. The `state_id` pseudo-role and any other non-area role are rejected — state travels through the `stateId` parameter and the `addresses.state_id` column, never as an assignment. Unknown roles are rejected as not defined by the country profile. All validation runs before any write, so a rejected payload persists nothing.

Validation always uses the persisted address row: unsaved or stale `country_code`/`state_id` on the caller model never widen or narrow the check. When `stateId` is passed it must match the persisted `state_id`; a contradictory explicit state is rejected instead of attaching another state's areas while the address stays put. Persist the state change first, then sync.

Pruning (`pruneIncompatibleAssignments`, called from `Address::updated` when country/state changes) keeps still-valid roles and drops only roles `validate()` reports. System cleanup that bulk-nulls `state_id` without model events must reuse the owner-agnostic `narrowToValidAssignments($persistedAddress, $currentMap)` seam and delete the diff cross-owner; the seam reads only geography and global area tables.

### Resolving assignment roles

```php
use AIArmada\Addressing\Support\CountryAddressProfileResolver;

$resolver = app(CountryAddressProfileResolver::class);

// Full definition (hierarchy + level) or null.
$definition = $resolver->definitionForRole($countryId, 'administrative_district');

// Level only, for labels and feature checks.
$level = $resolver->levelForRole($countryId, 'state_id');
```

Roles match `$level->assignmentRole ?? "{hierarchyKey}_{levelKey}"` against the first non-state level in hierarchy order. `state_id` resolves to the first state-kind level instead, since those levels carry no assignment role. Unknown countries, unknown roles, and `state_id` for profiles without a state level all return null. The `$country` parameter accepts a country ID, an ISO code, or a country model.

### Driving a cascade

```php
use AIArmada\Addressing\Support\CountryAddressProfileResolver;

$resolver = app(CountryAddressProfileResolver::class);

// Canonical render order: administrative_division, administrative_district,
// administrative_subdivision, postal_locality for MY.
$roles = $resolver->assignmentRoles($countryId);

// Declared parent level within the role's own hierarchy.
$parent = $resolver->parentLevel($countryId, 'administrative_subdivision');

// Area id scoping a role's options: the declared chain parent, an explicitly
// refinedBy role first, then the nearest preceding selected level when stored
// links prove the narrowing (a picked district narrows subdivisions and postal
// localities to its own rows), else the state root so district-less states
// keep working.
$parentId = $resolver->parentAreaIdForRole($countryId, 'administrative_subdivision', $stateId, $areaIdsByRole);

// Roles to clear when a role changes (declared descendants, levels refined by
// it, plus narrowed successors).
$reset = $resolver->successorRoles($countryId, 'administrative_district');

// Level gating a role's selector: the declared parent, except region-parented
// roles gate on an explicitly refinedBy level or the nearest preceding area
// level where links prove the narrowing is structural in the selected state
// (subdivisions and localities gate on the district in Johor, on the state
// in KL).
$gate = $resolver->effectiveParentLevel($countryId, 'administrative_subdivision', $stateId);

// Whether subdivision + locality share one grouped control: the package
// default groups them, but only where both roles resolve and gate on the
// same parent level. Apps override with
// addressing.fields.group_subdivision_locality.
$grouped = $resolver->shouldGroupSubdivisionLocality($countryId, $stateId);
```

`parentAreaIdForRole()` accepts a `$hasOptions` probe and `effectiveParentLevel()` a `$hasStructuralLinks` probe when a consumer's option query differs from the package default (custom caching, slug maps, or extra scopes). Both probes default to link-proven package queries, so consumers that query areas the standard way pass nothing.

### Contextual labels

```php
$resolver->levelLabel($countryId, 'administrative_district', $stateId, $areaIdsByRole);
```

Without a state the static level label applies. With one, the label joins the distinct area-type labels present under the role's resolved parent — narrowed like the options themselves — so a Johor district selector reads `District`, a Putrajaya locality selector reads `Precinct`, and mixed scopes keep a combined label (`Mukim / Bandar / Pekan`). Types resolve through provider overrides first (Kelantan calls districts `Jajahan`), else a headline rendering. Null when the country or role is unknown.

Malaysia declares its base type labels explicitly; state overrides still take precedence. Labels remain language-neutral and consumers own translation. Consumers can preserve an exact phrase translation first, then translate individual terms separated by ` / ` when no phrase translation exists.

Distinct-type lookups are memoised in request attributes by configured area model, connection, database, table prefix, parent, hierarchy type, ordered type filters, and level filters. Missing results are not cached, so a later seed or link is visible immediately. Labels still adapt when the selection changes. The cache holds raw types rather than translated labels, expires with the request, and is bypassed when no request is bound. Hierarchy writes clear the shared hierarchy bucket so the same request sees new containment and state links.

## Save and import postcode admin data

Use `PostalCodeWriter` for an operator-managed postcode row. Country and
postcode code identify the row; the action validates each manual coverage area
against the postcode country and changes only coverage with `source = manual`
and a null `source_id`. Imported coverage is preserved. If a submitted link
shares an imported link's area, postcode, relationship type, and source, the
writer reports a validation error. Metadata accepts an array or `null`.
Omitting metadata preserves the stored value. Passing `null` clears it.

```php
use AIArmada\Addressing\Contracts\PostalCodeWriter;

$postcodeId = app(PostalCodeWriter::class)->execute([
    'country_code' => 'MY',
    'code' => '47500',
    'is_active' => true,
    'metadata' => ['note' => 'Verified by operations'],
    'manual_coverage' => [
        [
            'area_id' => $area->getKey(),
            'relationship_type' => 'served_by',
            'is_primary' => true,
        ],
    ],
]);
$postcode = \AIArmada\Addressing\Support\ModelResolver::postalCodeClass()::query()->findOrFail($postcodeId);
```

For grouped import rows, `PostalCodeAdminImporter` returns the persisted postcode ID and accepts one postcode
and an explicit list of coverage edges. Every area is resolved by source and
source ID within the selected country before any mutation. Each edge preserves
its own source, source ID, relationship type, and primary flag. Only coverage
groups named in the input are replaced; an empty coverage list leaves current
coverage unchanged. Replacement scopes are `(source, source_id)`, while
uniqueness is enforced on `(area, postcode, relationship, source)`; an incoming
edge that would collide with a retained source ID is reported as a validation
conflict instead of overwriting the retained edge.

## Import Areas

### From a custom source

```php
use AIArmada\Addressing\Contracts\AddressAreaImporter;
use AIArmada\Addressing\Data\AddressAreaData;
use AIArmada\Addressing\Support\ArrayAddressAreaSource;

$source = new ArrayAddressAreaSource('my-source', [
    new AddressAreaData(
        source: 'my-source',
        sourceId: '1',
        countryCode: 'MY',
        type: 'state',
        name: 'Selangor',
    ),
]);

$result = app(AddressAreaImporter::class)->execute($source);

echo $result->created; // 1
```

### From CSV

```bash
php artisan address:import-areas --csv=/path/to/areas.csv --source-key=my-source
```

CSV format:

```csv
source_id,country_code,type,name,native_name,code,parent_source_id,level,latitude,longitude,hierarchy_type,relationship_type,metadata,source_payload
1,MY,state,Selangor,Selangor,SGR,,1,3.0738,101.5183,,,{},{}
```

Re-imports are idempotent: rows without changes are reported as skipped. Parent checks apply to new and existing rows alike: the parent must belong to the same country, sit at a lower level, and never close a cycle through persisted or staged rows. A repeated source id later in the file wins. Dry-run mode stages the same graph without writing or firing model events, so children of parents earlier in the payload validate exactly as on a real import. Re-imports never reactivate areas an operator deactivated; pass `--reactivate` (or `reactivate: true`) to opt back in:

```bash
php artisan address:import-areas --csv=/path/to/areas.csv --source-key=my-source --reactivate
```

Existing rows are updated through Eloquent `save()`, so model observers may mutate or cancel an update. A cancelled update is reported as skipped and leaves the stored area and its provider relationships unchanged. The country of an existing area is immutable: a feed row that changes it is reported as a failure instead of moving the area and breaking its references.

### Saving a single area

```php
use AIArmada\Addressing\Contracts\AddressAreaWriter;

$areaId = app(AddressAreaWriter::class)->handle([
    'country_id' => $country->id,
    'parent_id' => $district->id,
    'type' => 'mukim',
    'name' => 'Mukim Baru',
]);
$area = \AIArmada\Addressing\Support\ModelResolver::areaClass()::query()->findOrFail($areaId);

// Pass an existing record ID as the second argument to update it.
```

`handle()` validates that the country exists and the parent belongs to the
same country, derives the slug from the name, and honors an explicit
`is_active` boolean (omitted keeps the column default on create and the
stored value on update). The country of an existing area cannot be changed;
create a replacement area and remap its references instead. Source-owned `contains` edges follow the parent:
a parent-only move carries existing edges with their hierarchy types, a
detach clears them and `parent_source_id`, and unrelated sources or
relationship types are left untouched. Manual rows use
`source: 'manual'` by default so provider reseeds never touch them. The
Filament adapter calls this action from its area create/edit pages.

Manual area aliases use their own core actions so provider-owned names remain
protected across entry points:

```php
use AIArmada\Addressing\Contracts\AddressAreaAliasDeleter;
use AIArmada\Addressing\Contracts\AddressAreaAliasWriter;

$aliasId = app(AddressAreaAliasWriter::class)->handle((string) $area->getKey(), [
    'name' => 'Shah Alam',
    'name_type' => 'alternative',
    'is_preferred' => false,
]);

$aliasId = app(AddressAreaAliasWriter::class)->handle((string) $area->getKey(), [
    'name' => 'Shah Alam City',
], $aliasId);

app(AddressAreaAliasDeleter::class)->execute((string) $area->getKey(), $aliasId);
```

The actions reload and lock the area and any supplied alias before checking
persisted ownership and parent identity. Provider-sourced aliases cannot be
edited or deleted through these actions.

## HasAddresses Trait

```php
use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;

class Customer extends Model
{
    use HasAddresses;
}

$customer = Customer::find(1);
$address = Address::find(1);

$customer->attachAddress($address, type: 'shipping', isPrimary: true);

$primary = $customer->primaryAddress('shipping');
$addresses = $customer->addressesOfType('billing');
```

For admin views that need one row per attachment, `addressAttachments()` is a
`MorphMany` relation to the pivot model. It preserves the attachment ID,
addressable type, label, primary flag, validity dates, owner, and metadata;
`addresses()` remains the relation for traversing address models.

```php
$attachments = $customer->addressAttachments()->with('address')->get();
```

### Update an address attachment

Use the core action when changing one persisted addressable pivot. It validates
the address and parent under the current owner, rechecks the pivot identity,
and updates the typed relationship and primary flag transactionally.

```php
use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;

$attachment = Addressable::query()->findOrFail($attachmentId);

$attachmentId = app(AddressAttachmentWriter::class)->execute((string) $attachment->getKey(), [
    'type' => 'billing',
    'label' => 'Accounts office',
    'is_primary' => true,
]);

app(AddressAttachmentWriter::class)->detach($attachmentId);
```

The action refuses a duplicate address/type attachment and changes primary
status only within that addressable owner's matching type.

Address instances and attachment pivots are owner-scoped. Resolve the
addressable and the address inside the same owner context before attaching:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

OwnerContext::withOwner($owner, function () use ($customer, $address): void {
    $customer->attachAddress($address, type: 'shipping', isPrimary: true);
});
```

Global address records require explicit global context and are not implicitly
shared with tenants.

`primaryAddress()` re-checks an already-loaded `addresses` collection against
the current owner before using it: both the address and its pivot must be
visible, original owner state wins over caller mutations, and
`OwnerScopeOverride` suppression is honoured. A partial preload that omits
owner columns abandons the cache and runs a fresh scoped query instead of
trusting a null-looking tuple; full eager loads still hit the cache with no
query.

Assignment visibility follows the parent address through the configured
`address` relation, so custom address tables, keys, and extra visibility
scopes apply. Deleting a reference area still clears its assignments
cross-owner by design.

The customers package uses the shared `addresses()` relation for checkout
hydration and typed billing/shipping defaults. Attach and resolve addresses
inside the same owner context; no package-local address storage or bridge is
required.

Raw queries against `addresses`, `addressables`, or `address_snapshots` must
apply the shared owner query primitive. Reference geography tables are
intentionally global and do not use owner scoping.

> **info**
>
> `primaryAddress()` and `addressesOfType()` only consider pivot rows whose `valid_from` / `valid_until` window includes the current time.
>
> Use `scopeWithPrimaryAddress()` when you want to eager-load the current primary subset for display.

## Filter Addressable Models by Location

`AddressLocationScope` applies canonical geography criteria through an addressable relation. It does not assume that the address is primary or that the relation uses a particular validity window.

```php
use AIArmada\Addressing\Data\AddressLocationData;
use AIArmada\Addressing\Support\AddressLocationScope;

$location = AddressLocationData::fromArray([
    'country_id' => $malaysia->id,
    'state_id' => $selangor->id,
    'area_assignments' => [
        'administrative_district' => $petalingDistrict->id,
    ],
]);

$institutions = app(AddressLocationScope::class)
    ->apply(Institution::query(), $location)
    ->get();
```

Pass a relation name when the addressable relation is not named `addresses`.

## Address Snapshots

```php
use AIArmada\Addressing\Contracts\AddressSnapshotWriter;
use AIArmada\Addressing\Data\AddressData;

$snapshotId = app(AddressSnapshotWriter::class)->execute(
    snapshotableType: $order->getMorphClass(),
    snapshotableId: $order->getKey(),
    address: (string) $shippingAddress->getKey(),
    reason: 'order_placed',
);

// Snapshots are immutable — subsequent changes to the original address
// do not affect existing snapshots.
```

Snapshot reasons are nullable, but a supplied reason must be a non-empty
string. Use stable lowercase identifiers such as `order_shipping`,
`order_placed`, or `event_location`; the value records the domain event that
created the immutable snapshot. An optional `label` parameter stores a
human-readable tag alongside the snapshot.

## Formatting

```php
use AIArmada\Addressing\Contracts\AddressFormatter;
use AIArmada\Addressing\Data\AddressData;

$address = AddressData::from([
    'line1' => '123 Jalan Ampang',
    'city' => 'Kuala Lumpur',
    'postcode' => '50450',
    'country' => 'Malaysia',
    'countryCode' => 'MY',
]);

$formatted = app(AddressFormatter::class)->format($address);
// "123 Jalan Ampang
//  50450 Kuala Lumpur
//  Malaysia"
```

When `countryCode` is present, the action uses the configured country-specific formatter when one is available. Otherwise it uses the generic line-based formatter. The generic path preserves sparse street lines and zero values, and the US/CA/AU/BR/MX full state-name lookups are case-insensitive.

Saving an `Address` regenerates `formatted_address` and `formatted_lines` automatically whenever address inputs change, unless you explicitly set a formatted value on that save. Saves that touch no address inputs skip normalization entirely.

## Normalization

```php
use AIArmada\Addressing\Contracts\AddressNormalizer;

$address = app(AddressNormalizer::class)->normalize([
    'street_address' => '123 Jalan Ampang',
    'zip_code' => '50450',
]);

echo $address->line1; // "123 Jalan Ampang"
echo $address->postcode; // "50450"
```

## Validation

```php
use AIArmada\Addressing\Contracts\AddressNormalizer;
use AIArmada\Addressing\Contracts\AddressValidator;
use AIArmada\Addressing\Rules\ValidPostalCode;

// Ensure countryCode is set (normalize() keeps it canonical), then validate.
$address = app(AddressNormalizer::class)->normalize($input);
$violations = app(AddressValidator::class)->validate($address);
// ['postcode' => 'The postcode [ABCDE] is not a valid MY postcode.']
// Empty array when valid.

// Postcode-only checks (presence stays the `required` rule's job):
Validator::make($input, [
    'postcode' => ['required', new ValidPostalCode('MY')],
]);
```

Profiles live in `resources/data/address-validation.json` (212 countries:
postcode pattern, required `AddressData` fields, informational uppercase
fields). Patterns are commerceguys shapes curated to the bundled storage
forms — outward-only, prefixed, and prefix-level stores validate alongside
full user input — and every bundled postcode (836,694 rows) matches its
country's pattern. `state`/`city` requirements accept the stored id or the
text; resolve the text before formatting, since formatters print only what
the DTO carries. Known countries without a profile pass unconstrained,
while unknown codes fail once countries are seeded. Formatters never
validate; they print supplied codes exactly as given.

## AddressDataCast

```php
use AIArmada\Addressing\Casts\AddressDataCast;

protected function casts(): array
{
    return [
        'shipping_address' => AddressDataCast::class,
    ];
}
```

This allows JSON columns to be cast to/from `AddressData` objects.

## Navigation Links

Navigation links let you store manual Google Maps and Waze URLs on addresses. Manual links always win over generated links. Stored URLs must be valid `http`/`https` URLs; anything else is discarded on write.

### Storing Links

```php
use AIArmada\Addressing\Data\AddressData;

$address = AddressData::from([
    'line1' => 'Jalan Tuanku Abdul Halim',
    'city' => 'Kuala Lumpur',
    'countryCode' => 'MY',
    'google_maps_url' => 'https://maps.app.goo.gl/example',
    'waze_url' => 'https://waze.com/ul?ll=3.1712,101.6678&navigate=yes',
]);
```

### Building Navigation Links

```php
use AIArmada\Addressing\Contracts\AddressNavigationLinks;
use AIArmada\Addressing\Data\AddressData;

$links = app(AddressNavigationLinks::class)->build(AddressData::from($address->attributesToArray()));

echo $links['google_maps_url']; // manual link or generated fallback
echo $links['google_maps_source']; // 'manual' | 'navigation_links' | 'generated_place_id' | 'generated_coordinates' | 'generated_formatted_address'
echo $links['waze_url'];
echo $links['waze_source'];
```

### Priority Rules

**Google Maps:** manual → `navigation_links.google_maps.url` → Place ID → coordinates → formatted address → null

**Waze:** manual → `navigation_links.waze.url` → coordinates → formatted address → null

### Snapshots

Navigation links are copied into snapshots and preserved even when the original address is later edited.

## Location Slug Segments

`LocationSlugSegments` resolves canonical location names from the global geography reference data so hosts can build location-disambiguated slugs (`grand-hall-kuala-lumpur-my`) from canonical names rather than free-text input:

```php
use AIArmada\Addressing\Support\LocationSlugSegments;

$suffix = LocationSlugSegments::suffix(
    ['city' => 'Kuala Lumpur', 'state_id' => $stateId, 'country_id' => $countryId],
    cityAreaId: $subdivisionAreaId,
    stateAreaId: $districtAreaId,
);
// 'kuala-lumpur-wilayah-persekutuan-my'
```

Each level prefers the literal address string, then the canonical name for the referenced geography id, then the assigned area name; consecutive duplicates collapse to one. Pass `preferLiteralCountry: false` when the referenced country's ISO code should win over the literal `country_code`. Granular resolvers (`areaName()`, `cityName()`, `stateName()`, `countryCode()`) are available when you need a single level.

## Proximity & Distance Queries

`GeoDistance` builds an index-friendly bounding box pre-filter and a PostgreSQL clamped Haversine SQL expression (`least/greatest`) so identical coordinates cannot throw `acos(1.0000000000000002)` domain errors:

```php
use AIArmada\Addressing\Support\GeoDistance;

$box = GeoDistance::boundingBox($latitude, $longitude, $radiusKm);
$distanceSql = GeoDistance::haversineSql('addresses.latitude', 'addresses.longitude');
$bindings = GeoDistance::haversineBindings($latitude, $longitude);

$query
    ->whereBetween('addresses.latitude', [$box['min_lat'], $box['max_lat']])
    ->whereBetween('addresses.longitude', [$box['min_lng'], $box['max_lng']])
    ->whereRaw("{$distanceSql} <= ?", [...$bindings, $radiusKm])
    ->orderByRaw("{$distanceSql} asc", $bindings);
```

## Console commands

| Command | Purpose |
|---|---|
| `address:seed-geographies {country?}` | Seed state/city data from configured providers. One ISO2 code, or every registered provider when omitted |
| `address:import-areas {source?} {--csv=} {--source-key=} {--dry-run} {--reactivate}` | Import areas from a key registered in `addressing.area_sources`, or from a CSV file via `--csv` |
| `address:resolution-gaps {--country=} {--days=30} {--reason=} {--status=} {--limit=20}` | Report unmatched/ambiguous name gaps |
| `address:export-gap-aliases {--country=} {--prune}` | Emit admin-matched aliases as provider `areaNames()` entries |

### Seeders

Countries, country references, states, and cities are loaded by seeders, not commands:

```bash
php artisan db:seed --class="AIArmada\Addressing\Database\Seeders\AddressingSeeder"
```

`AddressingSeeder` runs `AddressingDatasetSeeder` — the same action the removed `address:seed*`
commands called, so nothing was lost in the move to seeders. `AddressCountrySeeder` covers the
ISO countries layer on its own, and `PostalCodeSeeder` covers every bundled postcode dataset.

Per-country provider geography stays on the command: `address:seed-geographies {country?}`.
Per-country postcodes stay on `address:seed-postal-codes {country?}`. Both commands always
show progress; the underlying actions run silently without a progress callback, which is
what queued jobs and tests want.

Malaysia postcode coverage uses the source `my_postal_v1` and is seeded through
`PostalCodeSeeder`.

## Spatial queries

Enable the corresponding [spatial option](03-configuration.md#optional-spatial-columns) and run its migration before calling these scopes. All coordinate arguments use WGS 84 degrees in latitude, longitude order. The address scopes preserve the package's owner boundary.

```php
use AIArmada\Addressing\Contracts\AddressAreaBoundaryWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;

$nearby = Address::query()->withinRadius(48.0, -126.0, 5_000)->get();
$geohashMatches = Address::query()->inGeohash('c0w3h')->get();
$cellMatches = Address::query()->inH3Cell(48.0, -126.0)->get();

$area = AddressArea::query()->where('slug', 'example-area')->firstOrFail();
app(AddressAreaBoundaryWriter::class)->execute(
    $area->id,
    'POLYGON((-126 48,-125 48,-125 49,-126 49,-126 48))',
);

$coveringAreas = AddressArea::query()->coveringPoint(48.0, -126.0)->get();
```

`withinRadius()` takes meters. `inGeohash()` matches a lowercase prefix of 1 to 12 characters, and `inH3Cell()` finds records in the resolution-9 cell containing the given coordinates. All three scopes also work on `AddressArea`. Geohash and H3 matches represent grid cells. Use `withinRadius()` for a distance cutoff.

`coveringPoint()` includes points on the edge. The boundary action accepts two-dimensional Polygon or MultiPolygon WKT in longitude, latitude order. Pass `null` to clear a boundary. Split shapes that cross the antimeridian before storing them as a multipolygon. The action writes shared reference data and should be called from an authorized administrative or import path.


## Primary address reads

`PrimaryAddressReader::attachment($subjectType, $subjectId, $type)` returns the current primary attachment and its address with country and state relationships loaded. `address()` returns the address directly. Both use the current exact owner context and require a canonical, existing addressable identity.
