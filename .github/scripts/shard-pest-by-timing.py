#!/usr/bin/env python3
import glob
import json
import math
import statistics
import sys
import xml.etree.ElementTree as ET
from collections import defaultdict
from pathlib import Path, PurePosixPath

DEFAULT_SEED_PATH = Path("tests/.pest/shards.json")
ISOLATED_REWARDS_TESTS = (
    "tests/src/Rewards/Ledgers/RewardLedgerRaceTest.php",
    "tests/src/Rewards/Core/RewardCoreRaceTest.php",
    "tests/src/Rewards/Ledgers/RewardAdminRecipientLabelPostgresTest.php",
    "tests/src/Rewards/Ledgers/RewardPayoutPostgresRaceTest.php",
)

ISOLATED_ENGINE_SUITES = {
    "addressing": ("tests/src/Addressing/Postgres/ReseedingTest.php",),
    "affiliates": ("tests/src/Affiliates/Engine", "tests/src/AffiliateCashPosting"),
    "cart": ("tests/src/Cart/Feature/Engine",),
    "checkout": ("tests/src/Checkout/Engine",),
    "communications": ("tests/src/Communications/Engine",),
    "orders": ("tests/src/Orders/Engine",),
    "signals": ("tests/src/Signals/Feature/Engine",),
}
ISOLATED_SPATIAL_TESTS = ("tests/src/Addressing/Support/SpatialLocationTest.php",)


def isolated_engine_suites(affected):
    selected = set(ISOLATED_ENGINE_SUITES) if affected == "all" else set(json.loads(affected))
    return [suite for package, suites in ISOLATED_ENGINE_SUITES.items() if package in selected for suite in suites]


def isolated_test_files():
    files = set(ISOLATED_REWARDS_TESTS + ISOLATED_SPATIAL_TESTS)
    for suite in isolated_engine_suites("all"):
        path = Path(suite)
        if path.suffix == ".php":
            files.add(suite)
        else:
            files.update(p.as_posix() for p in path.rglob("*Test.php") if p.is_file())
    return files


def normalize(raw):
    if not raw or "::" in raw:
        raw = raw.split("::", 1)[0] if raw else ""
    parts = PurePosixPath(raw.replace("\\", "/")).parts
    for index in range(len(parts) - 1):
        if parts[index:index + 2] == ("tests", "src"):
            candidate = "/".join(parts[index:])
            if candidate.endswith(".php"):
                return candidate
    return None


def class_to_path(name):
    if not name:
        return None
    cleaned = name.strip()
    if cleaned.startswith("Tests\\src\\"):
        return "tests/" + cleaned[len("Tests\\"):].replace("\\", "/") + ".php"
    if cleaned.startswith("AIArmada\\Commerce\\Tests\\"):
        return "tests/src/" + cleaned[len("AIArmada\\Commerce\\Tests\\"):].replace("\\", "/") + ".php"
    return None


def load(path):
    if not path.exists():
        return {}
    values = json.loads(path.read_text())
    return {
        name: float(value)
        for name, value in values.items()
        if isinstance(value, (int, float)) and math.isfinite(value) and value >= 0
    }


def load_seed(seed_path=DEFAULT_SEED_PATH):
    if not seed_path.exists():
        return {}
    raw = json.loads(seed_path.read_text())
    entries = raw.get("timings", {}) if isinstance(raw, dict) else {}
    seeded = {}
    for class_name, duration in entries.items():
        if not isinstance(duration, (int, float)) or not math.isfinite(duration) or duration < 0:
            continue
        mapped = class_to_path(class_name)
        if mapped:
            seeded[mapped] = float(duration)
    return seeded


def load_effective(path, seed_path=DEFAULT_SEED_PATH):
    timings = load_seed(seed_path)
    timings.update(load(path))
    return timings


def resolve_junit_file(node):
    return normalize(node.get("file", "")) or class_to_path(node.get("name", "")) or class_to_path(node.get("class", ""))


def merge(path, pattern):
    values = load(path)
    observed = defaultdict(float)
    for filename in sorted(glob.glob(pattern, recursive=True)):
        root = ET.parse(filename).getroot()

        def visit(node):
            file = resolve_junit_file(node)
            if node.tag == "testsuite" and file and node.get("time") is not None:
                observed[file] += float(node.get("time"))
                return
            if node.tag == "testcase" and file:
                observed[file] += float(node.get("time", "0"))
                return
            for child in node:
                visit(child)

        visit(root)
    if not observed:
        raise ValueError("No file-level timings found in JUnit artifacts")
    for name, duration in observed.items():
        if math.isfinite(duration) and duration >= 0:
            values[name] = duration
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(values, sort_keys=True, indent=2) + "\n")


def select(path, index, total, roots, seed_path=DEFAULT_SEED_PATH):
    if not 1 <= index <= total:
        raise ValueError("Invalid shard index or total")
    paths = ["tests/src"] if roots == "all" else json.loads(roots)
    files = set()
    for item in paths:
        root = Path(item)
        if not root.exists():
            raise ValueError(f"Missing test root: {root}")
        files.update(
            p.as_posix()
            for p in ([root] if root.is_file() else root.rglob("*Test.php"))
            if p.is_file() and p.name.endswith("Test.php")
        )
    files.difference_update(isolated_test_files())
    timings = load_effective(path, seed_path=seed_path)
    known = [value for name, value in timings.items() if name in files and value > 0]
    default = statistics.median(known) if known else 1.0

    def weight(name):
        return timings.get(name, default) or default

    bins = [[] for _ in range(total)]
    loads = [0.0] * total
    for name in sorted(files, key=lambda name: (-weight(name), name)):
        bucket = min(range(total), key=lambda i: (loads[i], len(bins[i]), i))
        bins[bucket].append(name)
        loads[bucket] += weight(name)
    # Preserve longest-first order within each shard so ParaTest's FIFO queue
    # starts the slowest test files first across local worker processes.
    return bins[index - 1]


def configuration(output, files):
    # ParaTest accepts one path; use explicit PHPUnit file entries to preserve
    # the shard and longest-first execution order without positional arguments.
    ET.register_namespace("xsi", "http://www.w3.org/2001/XMLSchema-instance")
    tree = ET.parse("phpunit.xml")
    root = tree.getroot()
    suites = root.find("testsuites")
    if suites is None or len(suites) != 1:
        raise ValueError("Review sharding for the changed PHPUnit suite configuration")
    suite = suites[0]
    if len(suite) != 1 or suite[0].tag != "directory" or suite[0].text != "tests/src" or suite[0].attrib:
        raise ValueError("Review sharding for the changed PHPUnit test discovery configuration")
    if not files or len(files) != len(set(files)):
        raise ValueError("Empty or duplicate shard file list")
    suite.remove(suite[0])
    for file in files:
        if normalize(file) != file or not Path(file).is_file():
            raise ValueError(f"Invalid shard path: {file}")
        ET.SubElement(suite, "file").text = file
    tree.write(output, encoding="utf-8", xml_declaration=True)


if __name__ == "__main__":
    if sys.argv[1:] == ["isolated-rewards"]:
        print("\n".join(ISOLATED_REWARDS_TESTS))
        sys.exit(0)
    if sys.argv[1:2] == ["isolated-engines"] and len(sys.argv) == 3:
        print("\n".join(isolated_engine_suites(sys.argv[2])))
        sys.exit(0)
    if sys.argv[1:] == ["isolated-spatial"]:
        print("\n".join(ISOLATED_SPATIAL_TESTS))
        sys.exit(0)
    command, path, *args = sys.argv[1:]
    if command == "merge" and len(args) == 1:
        merge(Path(path), args[0])
    elif command == "select" and len(args) == 3:
        for file in select(Path(path), int(args[0]), int(args[1]), args[2]):
            print(file)
    elif command == "configuration" and not args:
        configuration(Path(path), sys.stdin.read().splitlines())
    else:
        raise SystemExit("Usage: merge TIMINGS GLOB | select TIMINGS INDEX TOTAL ROOTS | configuration OUTPUT | isolated-rewards | isolated-engines AFFECTED | isolated-spatial")
