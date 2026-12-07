#!/usr/bin/env python3
import importlib.util
import json
import math
import os
import re
import statistics
from collections import defaultdict, deque
from pathlib import Path

NAMESPACE_RE = re.compile(r"AIArmada\\[A-Za-z0-9_\\]+")
MAX_LINT_OUTPUT_BYTES = 24_000
MAX_AFFECTED_DIRS = 15
FULL_CPU_RATIO = 0.55


def _load_sharder():
    spec = importlib.util.spec_from_file_location(
        "shard_pest_by_timing",
        Path(__file__).resolve().with_name("shard-pest-by-timing.py"),
    )
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def _load_pint_not_paths():
    pint_path = Path("pint.json")
    if not pint_path.is_file():
        return set()
    data = json.loads(pint_path.read_text())
    return {entry.strip("/") for entry in data.get("notPath", []) if isinstance(entry, str)}


def _is_pint_excluded(path_str, not_paths):
    if path_str.endswith(".blade.php"):
        return True
    parts = Path(path_str).parts
    for excluded in not_paths:
        ex_parts = Path(excluded).parts
        if len(ex_parts) == 1 and ex_parts[0] in parts:
            return True
        if len(ex_parts) > 1:
            for idx in range(len(parts) - len(ex_parts) + 1):
                if parts[idx:idx + len(ex_parts)] == ex_parts:
                    return True
    return False


def _is_rector_included(path_str):
    if path_str.endswith(".blade.php"):
        return False
    parts = Path(path_str).parts
    if len(parts) < 2 or parts[0] not in ("packages", "tests"):
        return False
    if parts[0] == "packages" and len(parts) >= 3 and parts[2] == "vendor":
        return False
    return True


def _build_lint_scopes(mode, raw_php_files):
    if mode not in ("affected", "none"):
        return {
            "pint_scope": "full",
            "pint_files": [],
            "rector_scope": "full",
            "rector_files": [],
        }

    not_paths = _load_pint_not_paths()
    existing_php = sorted({f for f in raw_php_files if f.endswith(".php") and Path(f).is_file()})
    pint_candidates = [f for f in existing_php if not _is_pint_excluded(f, not_paths)]
    rector_candidates = [f for f in existing_php if _is_rector_included(f)]

    def finalize(candidates):
        if not candidates:
            return "skip", []
        encoded = json.dumps(candidates, separators=(",", ":"))
        if len(encoded.encode("utf-8")) > MAX_LINT_OUTPUT_BYTES:
            return "full", []
        return "files", candidates

    pint_scope, pint_files = finalize(pint_candidates)
    rector_scope, rector_files = finalize(rector_candidates)
    return {
        "pint_scope": pint_scope,
        "pint_files": pint_files,
        "rector_scope": rector_scope,
        "rector_files": rector_files,
    }


def _namespace_prefixes(manifests):
    mapping = {}
    for slug, data in manifests.items():
        psr4 = data.get("autoload", {}).get("psr-4", {})
        if isinstance(psr4, dict):
            for ns in psr4:
                mapping[ns.rstrip("\\")] = slug
    return sorted(mapping.items(), key=lambda item: -len(item[0]))


def _referenced_packages(root_path, prefixes):
    found = set()
    if not root_path.exists():
        return found
    for php_file in root_path.rglob("*.php"):
        if not php_file.is_file():
            continue
        text = php_file.read_text(errors="ignore")
        for match in NAMESPACE_RE.finditer(text):
            symbol = match.group(0)
            for prefix, slug in prefixes:
                if symbol == prefix or symbol.startswith(prefix + "\\"):
                    found.add(slug)
                    break
    return found


def _matches_conventional(slug, directory_name):
    studly = "".join(part.capitalize() for part in slug.split("-"))
    low = directory_name.casefold()
    return low == studly.casefold() or low.startswith((studly + "Scoped").casefold())


def _estimate_cpu_seconds(paths, timings):
    all_files = []
    for item in paths:
        root = Path(item)
        if root.is_dir():
            all_files.extend(p.as_posix() for p in root.rglob("*Test.php") if p.is_file())
        elif root.is_file() and root.name.endswith("Test.php"):
            all_files.append(root.as_posix())
    unique_files = sorted(set(all_files))
    known = [timings[f] for f in unique_files if f in timings and timings[f] > 0]
    default = statistics.median(known) if known else 1.0
    total = sum((timings.get(f, default) or default) for f in unique_files)
    return total, len(unique_files)


def resolve():
    count = int(os.environ.get("FULL_SHARDS", "8"))
    if count < 1:
        raise ValueError("FULL_SHARDS must be positive")
    target_shard_cpu = float(os.environ.get("TARGET_SHARD_CPU", "240"))
    if target_shard_cpu <= 0:
        raise ValueError("TARGET_SHARD_CPU must be positive")

    raw_php_files = json.loads(os.environ.get("CHANGED_PHP_FILES") or "[]")
    if not isinstance(raw_php_files, list) or any(not isinstance(file, str) for file in raw_php_files):
        raise ValueError("CHANGED_PHP_FILES must be a JSON array of paths")

    def full(mode="full"):
        result = {
            "mode": mode,
            "changed_packages": "all",
            "affected_packages": "all",
            "affected_test_paths": "all",
            "pest_shards": list(range(1, count + 1)),
            "estimated_cpu_seconds": None,
        }
        result.update(_build_lint_scopes(mode, raw_php_files))
        return result

    if (
        os.environ.get("EVENT_NAME") != "pull_request"
        or os.environ.get("CORE") == "true"
        or os.environ.get("RUN_FULL_SUITE") == "true"
    ):
        return full()

    files = json.loads(os.environ.get("CHANGED_FILES") or "[]")
    if not isinstance(files, list) or any(not isinstance(file, str) for file in files):
        raise ValueError("CHANGED_FILES must be a JSON array of paths")

    manifests = {
        p.parent.name: json.loads(p.read_text())
        for p in sorted(Path("packages").glob("*/composer.json"))
    }
    names = {data["name"]: slug for slug, data in manifests.items() if "name" in data}
    composer_reverse = defaultdict(set)
    for slug, data in manifests.items():
        for dependency in set(data.get("require", {})) | set(data.get("require-dev", {})):
            if dependency.startswith("aiarmada/") and dependency in names and names[dependency] != slug:
                composer_reverse[names[dependency]].add(slug)

    prefixes = _namespace_prefixes(manifests)
    import_reverse = defaultdict(set)
    if prefixes:
        for slug in manifests:
            for dep in _referenced_packages(Path("packages") / slug / "src", prefixes):
                if dep != slug:
                    import_reverse[dep].add(slug)

    tests_src = Path("tests/src")
    directories = {
        p.name: p
        for p in sorted(tests_src.iterdir())
        if p.is_dir() and any(p.rglob("*Test.php"))
    } if tests_src.is_dir() else {}

    dir_to_packages = defaultdict(set)
    package_to_dirs = defaultdict(set)
    for dir_name, dir_path in directories.items():
        conventional = [slug for slug in manifests if _matches_conventional(slug, dir_name)]
        if conventional:
            for slug in conventional:
                dir_to_packages[dir_name].add(slug)
                package_to_dirs[slug].add(dir_name)
        elif prefixes:
            refs = _referenced_packages(dir_path, prefixes)
            non_support = {slug for slug in refs if slug != "commerce-support"}
            owners = non_support if non_support else refs
            for slug in owners:
                dir_to_packages[dir_name].add(slug)
                package_to_dirs[slug].add(dir_name)

    changed, direct_dirs, test_only_packages = set(), set(), set()
    for file in files:
        parts = Path(file).parts
        if len(parts) >= 3 and parts[0] == "packages":
            if parts[1] not in manifests:
                return full("full-unmapped")
            changed.add(parts[1])
        elif len(parts) >= 4 and parts[:2] == ("tests", "src"):
            if parts[2] not in directories:
                return full("full-unmapped")
            direct_dirs.add(parts[2])
        elif parts == ("tests", "isolated", "EventsWithoutCommerceTest.php") and "events" in manifests:
            test_only_packages.add("events")
            if "Events" in directories:
                direct_dirs.add("Events")
        elif parts == ("tests", "FullScale", "Addressing", "PhilippinesFullScaleSeedTest.php") and "addressing" in manifests:
            # Executed by the dedicated geography-full-scale job, outside phpunit.xml's tests/src suite.
            continue
        else:
            return full("full-unmapped")

    for dir_name in direct_dirs:
        if not dir_to_packages[dir_name]:
            return full("full-unmapped")
        test_only_packages.update(dir_to_packages[dir_name])

    affected = set(changed) | test_only_packages
    # Include 1-hop optional runtime consumers of changed packages (src PHP imports).
    for slug in list(changed):
        affected.update(import_reverse[slug])

    pending = deque(sorted(affected))
    while pending:
        for dependent in sorted(composer_reverse[pending.popleft()]):
            if dependent not in affected:
                affected.add(dependent)
                pending.append(dependent)

    # Every changed package must resolve to at least one mapped test directory.
    if any(not package_to_dirs[slug] for slug in changed):
        return full("full-unmapped")

    selected = set(direct_dirs)
    for slug in affected:
        selected.update(package_to_dirs[slug])

    if not selected:
        result = {
            "mode": "none",
            "changed_packages": sorted(changed),
            "affected_packages": sorted(affected),
            "affected_test_paths": [],
            "pest_shards": [],
            "estimated_cpu_seconds": 0.0,
        }
        result.update(_build_lint_scopes("none", raw_php_files))
        return result

    selected_paths = sorted(directories[name].as_posix() for name in selected)
    sharder = _load_sharder()
    timings_path = Path(os.environ.get("TIMINGS_PATH", "var/cache/pest-timings.json"))
    timings = sharder.load_effective(timings_path)
    selected_cpu, selected_file_count = _estimate_cpu_seconds(selected_paths, timings)
    total_cpu, _ = _estimate_cpu_seconds(["tests/src"], timings) if tests_src.is_dir() else (0.0, 0)

    if len(selected) > MAX_AFFECTED_DIRS or (
        len(selected) > 4 and total_cpu > 0 and selected_cpu >= total_cpu * FULL_CPU_RATIO
    ):
        return full("full-threshold")

    shard_count = max(1, min(count, selected_file_count, math.ceil(selected_cpu / target_shard_cpu)))
    result = {
        "mode": "affected",
        "changed_packages": sorted(changed),
        "affected_packages": sorted(affected),
        "affected_test_paths": selected_paths,
        "pest_shards": list(range(1, shard_count + 1)),
        "estimated_cpu_seconds": round(selected_cpu, 1),
    }
    result.update(_build_lint_scopes("affected", raw_php_files))
    return result


if __name__ == "__main__":
    print(json.dumps(resolve(), separators=(",", ":")))
