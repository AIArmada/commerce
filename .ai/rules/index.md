# Project Rules Index

Before planning or editing, check every row for a glob matching the file's path and read every matching rule file. A file may match multiple rows.

| Applies to | Rule file |
| --- | --- |
| packages/addressing/src/Features/*/Actions/Seed*.php, packages/addressing/src/Features/*/EntryPoints/Commands/Seed*.php, packages/addressing/src/Support/CitySeedRowReader.php, packages/addressing/src/Support/SeedAddressingSummary.php, packages/addressing/database/seeders/**, packages/addressing/config/addressing.php | .ai/rules/addressing-seeding.md |
| packages/*/src/Contracts/**, packages/*/src/Contracts.php, packages/*/src/Data/**, packages/*/src/DTOs/**, packages/*/src/Api/** | .ai/rules/api-contracts.md |
| packages/addressing/resources/geography/*, packages/addressing/src/Geography/**, packages/addressing/docs/05-country-data.md, packages/addressing/docs/15-locality-expansion.md, tests/src/Addressing/Geography/* | .ai/rules/country-data-expansion.md |
| packages/** | .ai/rules/features.md |
| packages/*/src/Drivers/** | .ai/rules/host-boundaries.md |
| packages/addressing/resources/geography/malaysia-*, packages/addressing/src/Geography/Malaysia/**, packages/addressing/docs/05-country-data.md, packages/addressing/docs/15-locality-expansion.md, tests/src/Addressing/Geography/Malaysia* | .ai/rules/malaysia-locality-expansion.md |
| packages/commerce-support/** | .ai/rules/platform-core.md |
| packages/**, tests/**, verify/** | .ai/rules/verification-and-hygiene.md |
