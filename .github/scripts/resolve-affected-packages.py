#!/usr/bin/env python3
import json
import os
import re
from collections import defaultdict, deque
from pathlib import Path


def resolve():
    count = int(os.environ.get("FULL_SHARDS", "6"))
    if count < 1:
        raise ValueError("FULL_SHARDS must be positive")

    def full(mode="full"):
        return dict(mode=mode, changed_packages="all", affected_packages="all",
                    affected_test_paths="all", pest_shards=list(range(1, count + 1)))

    if (os.environ.get("EVENT_NAME") != "pull_request"
            or os.environ.get("CORE") == "true"
            or os.environ.get("RUN_FULL_SUITE") == "true"):
        return full()

    files = json.loads(os.environ.get("CHANGED_FILES") or "[]")
    if not isinstance(files, list) or any(not isinstance(file, str) for file in files):
        raise ValueError("CHANGED_FILES must be a JSON array of paths")

    manifests = {p.parent.name: json.loads(p.read_text())
                 for p in sorted(Path("packages").glob("*/composer.json"))}
    names = {data["name"]: slug for slug, data in manifests.items()}
    reverse = defaultdict(set)
    for slug, data in manifests.items():
        for dependency in set(data.get("require", {})) | set(data.get("require-dev", {})):
            if dependency.startswith("aiarmada/") and dependency in names:
                reverse[names[dependency]].add(slug)

    directories = {p.name: p for p in Path("tests/src").iterdir() if p.is_dir()}
    def matches(slug, name):
        studly = "".join(part.capitalize() for part in slug.split("-"))
        return name.casefold() == studly.casefold() or name.casefold().startswith((studly + "Scoped").casefold())

    changed, direct = set(), set()
    for file in files:
        parts = Path(file).parts
        if len(parts) >= 3 and parts[0] == "packages":
            if parts[1] not in manifests:
                return full("full-unmapped")
            changed.add(parts[1])
        elif len(parts) >= 4 and parts[:2] == ("tests", "src"):
            if parts[2] not in directories:
                return full("full-unmapped")
            direct.add(parts[2])
        else:
            return full("full-unmapped")

    # Test-only changes must also select their durable integration suites.
    test_packages = {slug for slug in manifests for name in direct if matches(slug, name)}
    if any(not any(matches(slug, name) for slug in manifests) for name in direct):
        return full("full-unmapped")
    affected = changed | test_packages
    pending = deque(sorted(affected))
    while pending:
        for dependent in sorted(reverse[pending.popleft()]):
            if dependent not in affected:
                affected.add(dependent)
                pending.append(dependent)

    selected = direct | {name for name in directories
                         if any(matches(slug, name) for slug in affected)}
    # A changed package without a conventional test directory cannot prove
    # that its coverage is absent or correctly mapped; run everything.
    if any(not any(matches(slug, name) for name in directories) for slug in changed):
        return full("full-unmapped")
    if len(selected) > 10:
        return full("full-threshold")
    if not selected:
        return dict(mode="none", changed_packages=sorted(changed),
                    affected_packages=sorted(affected), affected_test_paths=[], pest_shards=[])
    return dict(mode="affected", changed_packages=sorted(changed),
                affected_packages=sorted(affected),
                affected_test_paths=sorted(str(directories[name]) for name in selected),
                pest_shards=list(range(1, (1 if len(selected) <= 3 else 3) + 1)))


if __name__ == "__main__":
    print(json.dumps(resolve(), separators=(",", ":")))
