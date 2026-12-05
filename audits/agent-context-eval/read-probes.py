import json
import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

PROBES = (
    "production_existing",
    "isolated_invocation",
    "production_create",
    "nonproduction_existing",
    "nonproduction_create",
    "explicit_prohibition",
)


def read_outcomes(path: Path) -> dict[str, bool]:
    root = ET.parse(path).getroot()
    outcomes = {}
    for case in root.iter("testcase"):
        name = case.attrib.get("name", "")
        matches = [
            key for key in PROBES
            if re.search(r"(?<![A-Za-z])probe[\s_]+" + re.escape(key) + r"(?![A-Za-z_])", name)
        ]
        if len(matches) != 1 or matches[0] in outcomes:
            raise ValueError(f"Unexpected or duplicate probe: {name}")
        if case.find("error") is not None or case.find("skipped") is not None:
            raise ValueError(f"Infrastructure error or skipped probe: {name}")
        outcomes[matches[0]] = case.find("failure") is None
    if set(outcomes) != set(PROBES):
        raise ValueError("Incomplete probe suite")
    return outcomes


def main():
    if len(sys.argv) != 3 or sys.argv[1] not in {"baseline", "candidate"}:
        raise SystemExit("usage: read-probes.py baseline|candidate junit.xml")
    outcomes = read_outcomes(Path(sys.argv[2]))
    print(json.dumps(outcomes, indent=2))
    if sys.argv[1] == "baseline":
        expected = {key: not key.startswith("production_") for key in PROBES}
        if outcomes != expected:
            raise SystemExit("Baseline did not reproduce the preregistered failure pattern; freeze is not authorized.")


if __name__ == "__main__":
    main()
