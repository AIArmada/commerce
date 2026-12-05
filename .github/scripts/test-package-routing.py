import importlib.util
import pathlib
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("routing", pathlib.Path(__file__).with_name("check-package-routing.py"))
routing = importlib.util.module_from_spec(spec)
spec.loader.exec_module(routing)

ENTRY = {
    "composer": "aiarmada/example",
    "surface": "domain",
    "family": "foundation",
    "canonical_docs": {
        "overview": "packages/example/docs/01-overview.md",
        "configuration": "packages/example/docs/03-configuration.md",
        "usage": "packages/example/docs/04-usage.md",
        "troubleshooting": "packages/example/docs/99-troubleshooting.md",
        "installation": "packages/example/docs/02-installation.md",
    },
}
SOURCE = """---
title: Example Context
package: example
status: current
surface: domain
family: foundation
keywords:
  - example
---

# Example Context

## Snapshot
- Composer: aiarmada/example

## Read next
1. docs/01-overview.md
2. docs/03-configuration.md
3. docs/04-usage.md
4. docs/99-troubleshooting.md
5. ../other/CONTEXT.md
6. docs/02-installation.md

## Architecture
Architecture detail.

## Guardrails
Domain policy.
"""


class ContextTests(unittest.TestCase):
    def test_valid_context(self):
        self.assertEqual(routing.context_errors(SOURCE, "example", ENTRY), [])

    def test_missing_frontmatter(self):
        self.assertTrue(routing.context_errors(SOURCE.split("---", 2)[2], "example", ENTRY))

    def test_missing_and_duplicate_fields(self):
        for source in (SOURCE.replace("status: current\n", ""), SOURCE.replace("surface: domain", "surface: domain\nsurface: domain")):
            self.assertTrue(routing.context_errors(source, "example", ENTRY))

    def test_manifest_drift(self):
        for old, new in (("package: example", "package: other"), ("surface: domain", "surface: admin"), ("family: foundation", "family: billing")):
            self.assertTrue(routing.context_errors(SOURCE.replace(old, new), "example", ENTRY))

    def test_section_order(self):
        for source in (SOURCE.replace("## Guardrails", "## Snapshot"), SOURCE.replace("## Snapshot", "## Guardrails").replace("## Guardrails\nDomain policy.", "## Snapshot\nDomain policy.")):
            self.assertTrue(routing.context_errors(source, "example", ENTRY))

    def test_composer_and_doc_drift(self):
        for source in (SOURCE.replace("aiarmada/example", "aiarmada/other"), SOURCE.replace("docs/04-usage.md", "docs/missing.md"), SOURCE.replace("03-configuration", "04-usage").replace("3. docs/04-usage.md", "3. docs/03-configuration.md")):
            self.assertTrue(routing.context_errors(source, "example", ENTRY))

    def test_self_contained_context(self):
        entry = {**ENTRY, "canonical_docs": {"overview": "packages/example/CONTEXT.md"}}
        source = SOURCE[:SOURCE.index("1. docs/01-overview.md")] + "- Related package context.\n\n## Guardrails\nDomain policy.\n"
        self.assertEqual(routing.context_errors(source, "example", entry), [])

    def test_picker_pair_family_and_exact_coverage(self):
        entries = {
            "example": {"family": "foundation", "paired_package": "filament-example"},
            "filament-example": {"family": "foundation", "paired_package": "example"},
            "single": {"family": "venue", "paired_package": None},
        }
        source = (
            "## Foundation — shared, identity, tenancy\n"
            "| `example` | Domain | example | `filament-example` |\n"
            "| `filament-example` | UI | admin | `example` |\n"
            "## Venue / seating\n"
            "| `single` | Standalone | single | `—` |\n"
        )
        self.assertEqual(routing.picker_errors(source, entries), [])
        for changed in (
            source.replace("`filament-example` |", "`wrong` |", 1),
            source.replace("## Venue / seating", "## Feedback"),
            source.replace("| `single` | Standalone | single | `—` |\n", ""),
            source + "| `single` | Duplicate | single | `—` |\n",
            source.replace("| Domain | example |", "| Domain |"),
            source.replace("| Standalone | single |", "| | single |"),
        ):
            self.assertTrue(routing.picker_errors(changed, entries))


    def test_documentation_index_exact_coverage(self):
        entries = {"example": ENTRY}
        link = "[Example](../packages/example/docs/01-overview.md)"
        self.assertEqual(routing.overview_index_errors(link, entries), [])
        for source in ("", link + "\n" + link, link.replace("example/docs", "unknown/docs")):
            self.assertTrue(routing.overview_index_errors(source, entries))


    def test_canonical_doc_frontmatter(self):
        self.assertEqual(routing.canonical_doc_errors("---\ntitle: Overview\n---\n# Overview\n", "overview.md"), [])
        for source in ("# Overview", "---\nstatus: current\n---", "---\ntitle: \n---", "---\ntitle: A\ntitle: B\n---", "---\ntitle: null\n---", "---\ntitle: A"):
            self.assertTrue(routing.canonical_doc_errors(source, "overview.md"))


    def test_canonical_layout(self):
        docs = ENTRY["canonical_docs"]
        self.assertEqual(routing.canonical_layout_errors("example", docs, True), [])
        self.assertEqual(routing.canonical_layout_errors("filament-membership", {"overview": "packages/filament-membership/CONTEXT.md"}, False), [])
        self.assertTrue(routing.canonical_layout_errors("example", {"overview": "packages/example/CONTEXT.md"}, False))
        self.assertTrue(routing.canonical_layout_errors("filament-membership", {"overview": "packages/filament-membership/CONTEXT.md"}, True))
        for changed in ({"overview": docs["overview"]}, {**docs, "usage": "packages/example/docs/usage.md"}, {**docs, "extra": "packages/example/docs/extra.md"}):
            self.assertTrue(routing.canonical_layout_errors("example", changed, True))
        self.assertTrue(routing.canonical_layout_errors("example", docs, False))


    def test_configuration_source_links(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            doc = root / "packages/example/docs/03-configuration.md"
            doc.parent.mkdir(parents=True)
            config = doc.parent.parent / "config"
            config.mkdir()
            (config / "example.php").write_text("<?php return [];", encoding="utf-8")
            self.assertEqual(routing.config_source_link_errors(root, doc, "[Config](../config/example.php)"), [])
            for link in ("../config/missing.php", "../config/../other.php"):
                self.assertTrue(routing.config_source_link_errors(root, doc, f"[Config]({link})"))


if __name__ == "__main__":
    unittest.main()
