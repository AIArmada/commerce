import json
import pathlib
import sys
from collections import Counter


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
        for path in [item["context"], *entry["canonical_docs"].values()]:
            require(path.startswith(f"packages/{package}/") and (root / path).is_file(), f"{package}: missing or misplaced document: {path}")
        require(set(entry["related_packages"]) <= set(packages), f"{package}: unknown related package")
        require(isinstance(entry["owner_scoped"], bool), f"{package}: owner_scoped must be boolean")

    picker = (root / "PACKAGES.md").read_text(encoding="utf-8").splitlines()
    picker_names = [line.split("|")[1].strip().strip("`") for line in picker if line.startswith("| `")]
    require(Counter(picker_names) == Counter(packages.keys()), "PACKAGES.md picker differs from Composer packages")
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
