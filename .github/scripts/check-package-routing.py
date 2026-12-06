import json
import pathlib
import re
import sys
from collections import Counter


CONTEXT_FIELDS = ("title", "package", "status", "surface", "family")
CONTEXT_SECTIONS = ("Snapshot", "Read next", "Guardrails")
DOC_ORDER = ("overview", "configuration", "usage", "troubleshooting", "installation")


def context_errors(source, package, entry):
    errors = []
    lines = source.splitlines()
    if not lines or lines[0] != "---" or "---" not in lines[1:]:
        return [f"{package}: missing context frontmatter"]
    end = lines.index("---", 1)
    fields = {}
    for line in lines[1:end]:
        match = re.fullmatch(r"([a-z_]+):\s*(.*)", line)
        if not match:
            continue
        key, value = match.groups()
        if key in fields:
            errors.append(f"{package}: duplicate context field: {key}")
        fields[key] = value.strip()
    for key in CONTEXT_FIELDS:
        if not fields.get(key):
            errors.append(f"{package}: missing context field: {key}")
    for key, expected in (("package", package), ("surface", entry["surface"]), ("family", entry["family"])):
        if fields.get(key) != expected:
            errors.append(f"{package}: context/manifest mismatch: {key}")
    headings = [(number, line[3:].strip()) for number, line in enumerate(lines[end + 1:], end + 1) if line.startswith("## ")]
    names = [name for _, name in headings]
    selected = [name for name in names if name in CONTEXT_SECTIONS]
    if tuple(selected) != CONTEXT_SECTIONS:
        errors.append(f"{package}: context sections must occur once in order: {', '.join(CONTEXT_SECTIONS)}")
        return errors
    snapshot = names.index("Snapshot")
    snapshot_body = "\n".join(lines[headings[snapshot][0] + 1:headings[snapshot + 1][0]])
    if entry["composer"] not in snapshot_body:
        errors.append(f"{package}: missing Composer name in Snapshot")
    read = names.index("Read next")
    read_body = "\n".join(lines[headings[read][0] + 1:headings[read + 1][0]])
    docs = entry["canonical_docs"]
    expected_paths = [docs[key].removeprefix(f"packages/{package}/") for key in DOC_ORDER if key in docs and docs[key] != f"packages/{package}/CONTEXT.md"]
    positions = [read_body.find(path) for path in expected_paths]
    if any(position < 0 for position in positions) or positions != sorted(positions) or len(set(positions)) != len(positions):
        errors.append(f"{package}: canonical documents missing or out of order in Read next")
    return errors


def overview_index_errors(source, entries):
    links = re.findall(r"\]\(\.\./(packages/[^)]+)\)", source)
    expected = Counter(entry["canonical_docs"]["overview"] for entry in entries.values())
    actual = Counter(links)
    if actual != expected:
        return [f"Documentation index drift: missing {sorted((expected - actual).elements())}; unexpected or duplicate {sorted((actual - expected).elements())}"]
    return []


CANONICAL_DOC_NAMES = {
    "overview": "01-overview.md",
    "installation": "02-installation.md",
    "configuration": "03-configuration.md",
    "usage": "04-usage.md",
    "troubleshooting": "99-troubleshooting.md",
}


def canonical_layout_errors(package, docs, has_docs_directory):
    context = f"packages/{package}/CONTEXT.md"
    expected = {key: f"packages/{package}/docs/{name}" for key, name in CANONICAL_DOC_NAMES.items()}
    if not has_docs_directory:
        if package != "filament-membership":
            return [f"{package}: missing canonical documentation directory"]
        expected = {"overview": context}
    if docs != expected:
        return [f"{package}: canonical documentation layout differs from expected: {expected}"]
    return []


def canonical_doc_errors(source, path):
    lines = source.splitlines()
    if not lines or lines[0] != "---" or "---" not in lines[1:]:
        return [f"{path}: missing YAML frontmatter"]
    end = lines.index("---", 1)
    titles = [line.split(":", 1)[1].strip() for line in lines[1:end] if re.match(r"^title\s*:", line)]
    if len(titles) != 1 or titles[0] in ("", '""', "''", "null", "~"):
        return [f"{path}: expected exactly one nonempty frontmatter title"]
    return []


CONFIG_SOURCE_LINK = re.compile(r"\]\((\.\./config/[^)\s]+\.php)\)")


def config_source_link_errors(root, doc, source):
    errors = []
    package = doc.parent.parent.resolve()
    config = package / "config"
    for link in CONFIG_SOURCE_LINK.findall(source):
        target = (doc.parent / link).resolve()
        if target.parent != config or not target.is_file():
            errors.append(f"{doc.relative_to(root)}: invalid package configuration source link: {link}")
    return errors


def picker_errors(source, entries):
    errors = []
    packages = []
    family = None
    for line in source.splitlines():
        if line.startswith("## "):
            label = re.split(r" — | / ", line[3:], maxsplit=1)[0]
            family = label.lower().replace(" ", "-")
        if not line.startswith("| `"):
            continue
        fields = [field.strip() for field in line.split("|")[1:-1]]
        if len(fields) != 4 or any(not field for field in fields):
            errors.append(f"Invalid package picker row: {line}")
            continue
        package = fields[0].strip("`")
        packages.append(package)
        entry = entries.get(package)
        if entry is None:
            continue
        pair = fields[3].strip("`")
        if (None if pair == "—" else pair) != entry["paired_package"]:
            errors.append(f"{package}: package picker pair drift")
        if family != entry["family"]:
            errors.append(f"{package}: package picker family drift")
    if Counter(packages) != Counter(entries.keys()):
        errors.append("PACKAGES.md picker differs from Composer packages")
    return errors


def validate(root):
    packages = {
        path.parent.name: json.loads(path.read_text(encoding="utf-8"))["name"]
        for path in root.glob("packages/*/composer.json")
    }
    index = json.loads((root / "docs/ai/package-index.json").read_text(encoding="utf-8"))
    manifest = json.loads((root / "docs/ai/package-manifests.json").read_text(encoding="utf-8"))
    entries = manifest["packages"]
    families = manifest["families"]
    indexed = {entry["package"]: entry for entry in index}
    errors = []

    def require(condition, message):
        if not condition:
            errors.append(message)

    require(len(indexed) == len(index), "Duplicate package index entries")
    require(set(indexed) == set(packages), f"Index package drift: {sorted(set(indexed) ^ set(packages))}")
    require(set(entries) == set(packages), f"Manifest package drift: {sorted(set(entries) ^ set(packages))}")
    family_counts = Counter(package for members in families.values() for package in members)
    require(family_counts == Counter(packages.keys()), "Each package must appear in exactly one family")
    for package in sorted(set(packages) & set(indexed) & set(entries)):
        item = indexed[package]
        entry = entries[package]
        for key in ("composer", "surface", "family", "keywords", "use_when"):
            require(item[key] == entry[key], f"{package}: index/manifest mismatch: {key}")
        require(item["composer"] == packages[package], f"{package}: Composer name drift")
        require(package in families.get(item["family"], []), f"{package}: incorrect family")
        pair = item["paired"]
        require(pair == entry["paired_package"], f"{package}: paired package drift")
        if pair is not None:
            require(pair != package and pair in indexed and indexed[pair]["paired"] == package, f"{package}: invalid reciprocal pair")
        require(item["context"] == f"packages/{package}/CONTEXT.md", f"{package}: invalid context path")
        require(item["overview"] == entry["canonical_docs"]["overview"], f"{package}: overview path drift")
        errors.extend(canonical_layout_errors(package, entry["canonical_docs"], (root / "packages" / package / "docs").is_dir()))
        for path in [item["context"], *entry["canonical_docs"].values()]:
            require(path.startswith(f"packages/{package}/") and (root / path).is_file(), f"{package}: missing or misplaced document: {path}")
        for path in entry["canonical_docs"].values():
            doc = root / path
            if doc.is_file():
                source = doc.read_text(encoding="utf-8")
                errors.extend(canonical_doc_errors(source, path))
                errors.extend(config_source_link_errors(root, doc, source))
        require(set(entry["related_packages"]) <= set(packages), f"{package}: unknown related package")
        require(isinstance(entry["owner_scoped"], bool), f"{package}: owner_scoped must be boolean")
        context = root / item["context"]
        if context.is_file():
            errors.extend(context_errors(context.read_text(encoding="utf-8"), package, entry))

    errors.extend(overview_index_errors((root / "docs/index.md").read_text(encoding="utf-8"), entries))
    errors.extend(picker_errors((root / "PACKAGES.md").read_text(encoding="utf-8"), entries))
    bundle = root / "packages/csuite"
    bundle_manifest = json.loads((bundle / "composer.json").read_text(encoding="utf-8"))
    require(bundle_manifest.get("type") == "metapackage", "csuite must remain a Composer metapackage")
    for directory in ("src", "config", "routes", "database"):
        require(not (bundle / directory).exists(), f"csuite must not own runtime {directory}")
    require(not bundle_manifest.get("autoload") and not bundle_manifest.get("extra", {}).get("laravel", {}).get("providers"), "csuite must not declare runtime autoload or Laravel providers")
    for name, version in bundle_manifest["require"].items():
        if name.startswith("aiarmada/"):
            require(name in packages.values() and name != bundle_manifest["name"] and version == "self.version", f"Invalid csuite bundle dependency: {name}")
    return errors, len(packages)


if __name__ == "__main__":
    errors, count = validate(pathlib.Path(__file__).resolve().parents[2])
    for error in errors:
        print(error, file=sys.stderr)
    print(f"Checked routing metadata for {count} Composer packages")
    sys.exit(bool(errors))
