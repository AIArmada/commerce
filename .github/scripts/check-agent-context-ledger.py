import csv
import json
import pathlib
import re
import sys
from collections import Counter

CLASSES = {"restates_code", "mechanically_enforceable", "irreducible_judgment"}
INVENTORY_HEADER = ["path", "bytes", "blob_sha", "role", "identical_blob_count", "claim_review"]
CLAIM_HEADER = ["path", "baseline_lines", "claim", "class", "evidence", "status"]


def load(path, header):
    with path.open(encoding="utf-8", newline="") as stream:
        reader = csv.reader(stream, delimiter="\t", quoting=csv.QUOTE_NONE)
        if next(reader, None) != header:
            raise ValueError(f"Unexpected schema: {path}")
        rows = list(reader)
        if any(len(row) != len(header) or any(not value.strip() for value in row) for row in rows):
            raise ValueError(f"Invalid or empty field: {path}")
        return rows


def validate(inventory, claims):
    paths = {row[0]: row for row in inventory}
    if len(paths) != len(inventory):
        raise ValueError("Duplicate inventory path")
    counts = Counter(row[2] for row in inventory)
    for path, size, blob, role, duplicates, review in inventory:
        if not size.isdecimal() or not re.fullmatch(r"[0-9a-f]{40}", blob):
            raise ValueError(f"Invalid frozen metadata: {path}")
        if not duplicates.isdecimal() or int(duplicates) != counts[blob]:
            raise ValueError(f"Wrong duplicate count: {path}")
    covered = set()
    unique = set()
    for path, lines, claim, category, evidence, status in claims:
        if path not in paths or category not in CLASSES:
            raise ValueError(f"Unknown path or class: {path}")
        if not re.fullmatch(r"\d+(?:-\d+)?(?:,\d+(?:-\d+)?)*", lines):
            raise ValueError(f"Invalid baseline line range: {path}")
        for span in lines.split(","):
            start, _, end = span.partition("-")
            if int(start) < 1 or (end and int(end) < int(start)):
                raise ValueError(f"Invalid baseline line order: {path}")
        key = (path, lines, claim, category)
        if key in unique:
            raise ValueError(f"Duplicate claim: {path}")
        unique.add(key)
        covered.add(path)
    preserved = set()
    for path, _, _, role, _, review in inventory:
        expected_role = (
            "executable-audit-asset" if re.fullmatch(r"docs/agents/audit/[^/]+\.py", path)
            else "structured-audit-asset" if re.fullmatch(r"docs/agents/audit/[^/]+\.json", path)
            else "non-instruction-asset" if path == "demo/public/robots.txt"
            else None
        )
        if expected_role is not None:
            if role != expected_role or review != "preserved_non_prose" or path in covered:
                raise ValueError(f"Non-prose asset must remain outside claim classification: {path}")
            preserved.add(path)
            continue
        if review == "preserved_non_prose" or role.endswith("-asset"):
            raise ValueError(f"Unapproved non-prose exclusion: {path}")
        if (review == "pending") == (path in covered):
            raise ValueError(f"Inventory/claim status mismatch: {path}")
    pending = sorted(row[0] for row in inventory if row[5] == "pending")
    if pending:
        raise ValueError("Frozen inventory has unclassified files: " + ", ".join(pending))
    pending_guidance = sorted(row[0] for row in inventory if row[3] == "agent-guidance" and row[0] not in covered)
    if pending_guidance:
        raise ValueError("Missing agent-guidance claim groups: " + ", ".join(pending_guidance))
    return {
        "pending_agent_guidance_files": len(pending_guidance),
        "candidate_files": len(paths),
        "candidate_bytes": sum(int(row[1]) for row in inventory),
        "files_with_claim_groups": len(covered),
        "preserved_non_prose_files": len(preserved),
        "preserved_non_prose_bytes": sum(int(paths[path][1]) for path in preserved),
        "pending_files": len(paths) - len(covered) - len(preserved),
        "claim_groups": len(claims),
        "classes": dict(sorted(Counter(row[3] for row in claims).items())),
        "claim_evidence_status": dict(sorted(Counter(row[5] for row in claims).items())),
        "claim_review_status": dict(sorted(Counter(row[5] for row in inventory).items())),
    }


def main():
    root = pathlib.Path(__file__).resolve().parents[2] / "audits"
    inventory = load(root / "agent-context-inventory.tsv", INVENTORY_HEADER)
    claims = load(root / "agent-context-claims.tsv", CLAIM_HEADER)
    print(json.dumps(validate(inventory, claims), indent=2))


if __name__ == "__main__":
    try:
        main()
    except ValueError as error:
        print(error, file=sys.stderr)
        sys.exit(1)
