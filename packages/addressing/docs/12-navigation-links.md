---
title: Navigation Links
---

# Navigation Links

## Purpose

Navigation links allow storing manual Google Maps URLs on addresses, with automatic fallback to generated links when manual links are absent.

## Breaking change for existing installations

Google Maps is now the only provider with dedicated fields. Remove the second provider URL argument from `AddressData` calls. If you use positional arguments, `navigationLinks` now follows `googleMapsUrl` directly. The builder returns only `google_maps_url`, `google_maps_source`, and `links`. Read custom provider data from `links`.

The updated create migrations apply to fresh installs. On existing databases, retire callers of the removed fields, preserve any needed URLs, then drop the obsolete provider URL column from the configured addresses and address snapshots tables. Keep `google_maps_url` and `navigation_links`. No values are converted automatically. Events installations also need the [venue space upgrade](../../events/docs/04-usage.md#managing-venues).

## Fields

| Column | Type | Description |
|--------|------|-------------|
| `google_maps_url` | text | Manually saved Google Maps URL |
| `navigation_links` | JSON | Additional navigation provider links (Apple Maps, Grab, etc.) |

## Manual vs Generated

- Manual URLs always win over generated URLs.
- Generated URLs are convenience fallbacks when no manual URL is set.
- Coordinates and formatted addresses remain the preferred structured data.

### Generation Sources

1. `google_maps_url` (manual)
2. `navigation_links.google_maps.url`
3. Place ID (when `google_place_id` is set) → `https://www.google.com/maps/search/?api=1&query={coord|formatted|line1}&query_place_id={place_id}`
4. Latitude/longitude → `https://www.google.com/maps/search/?api=1&query={lat},{lng}`
5. Formatted address → `https://www.google.com/maps/search/?api=1&query={address}`

## API Key Requirements

No API key is required to open Google Maps URLs. This feature does not perform any server-side URL fetching, expansion, or API calls.

## URL Normalization

The `Data\\NormalizeNavigationUrl` helper trims whitespace, validates HTTP(S) schemes, and rejects empty or invalid URLs. It does not fetch or expand URLs.

## Snapshots

When an address snapshot is created, navigation links are copied and preserved. Subsequent edits to the source address do not mutate existing snapshots.

## AddressData Aliases

All these input keys map to `googleMapsUrl`:

```
google_maps_url, googleMapsUrl, google_map_url, googleMapUrl, maps_url, mapsUrl
```

All these input keys map to `navigationLinks`:

```
navigation_links, navigationLinks, external_links, externalLinks
```
