import csv
import json
import pathlib
import re
import sys
import subprocess
from collections import Counter

CLASSES = {"restates_code", "mechanically_enforceable", "irreducible_judgment"}
INVENTORY_HEADER = ["path", "bytes", "blob_sha", "role", "identical_blob_count", "claim_review"]
CLAIM_HEADER = ["path", "baseline_lines", "claim", "class", "evidence", "status"]
STRUCTURE_HEADER = ["path", "baseline_line", "source_text", "reason"]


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
    duplicate_groups = {blob: count for blob, count in counts.items() if count > 1}
    blob_sizes = {row[2]: int(row[1]) for row in inventory}
    return {
        "identical_blob_groups": len(duplicate_groups),
        "redundant_blob_instances": sum(count - 1 for count in duplicate_groups.values()),
        "redundant_blob_bytes": sum((count - 1) * blob_sizes[blob] for blob, count in duplicate_groups.items()),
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


def line_ranges(numbers):
    ranges = []
    for number in sorted(numbers):
        if ranges and number == ranges[-1][1] + 1:
            ranges[-1][1] = number
        else:
            ranges.append([number, number])
    return [str(start) if start == end else f"{start}-{end}" for start, end in ranges]


def claim_line_coverage(nonblank, spans):
    covered = set()
    for span in spans:
        start, _, end = span.partition("-")
        covered.update(range(int(start), int(end or start) + 1))
    missing = nonblank - covered
    return {
        "nonblank_lines": len(nonblank),
        "covered_nonblank_lines": len(nonblank & covered),
        "uncovered_nonblank_lines": len(missing),
        "uncovered_ranges": line_ranges(missing),
    }


def structural_line_numbers(lines):
    return {
        number for number, line in enumerate(lines, 1)
        if re.fullmatch(rb"[ \t]*(?:\x60{3,}|~{3,}|-{3,}|\*{3,}|_{3,})[ \t]*", line)
    }


def uncovered_review_queue(nonblank, spans, structural):
    covered = set()
    for span in spans:
        start, _, end = span.partition("-")
        covered.update(range(int(start), int(end or start) + 1))
    missing = nonblank - covered
    formatting = missing & structural
    candidates = missing - structural
    return {
        "uncovered_formatting_lines": len(formatting),
        "uncovered_review_candidate_lines": len(candidates),
        "uncovered_review_candidate_ranges": line_ranges(candidates),
    }


def reviewed_structure_by_path(inventory, rows):
    paths = {row[0]: row for row in inventory}
    reviewed = {}
    for path, number, source, reason in rows:
        if path not in paths or paths[path][5] == "preserved_non_prose":
            raise ValueError(f"Invalid structural review path: {path}")
        if not number.isdecimal() or int(number) < 1:
            raise ValueError(f"Invalid structural review line: {path}:{number}")
        number = int(number)
        entries = reviewed.setdefault(path, {})
        if number in entries:
            raise ValueError(f"Duplicate structural review: {path}:{number}")
        entries[number] = (source, reason)
    return reviewed


def verified_structure_lines(path, source_lines, spans, reviews):
    covered = set()
    for span in spans:
        start, _, end = span.partition("-")
        covered.update(range(int(start), int(end or start) + 1))
    for number, (source, _) in reviews.items():
        if number > len(source_lines) or source_lines[number - 1].decode("utf-8") != source:
            raise ValueError(f"Structural review does not match frozen source: {path}:{number}")
        if number in covered:
            raise ValueError(f"Structural review overlaps a claim: {path}:{number}")
    return set(reviews)


def verified_navigation_targets(claims, source_blobs, by_blob):
    import posixpath

    verified = 0
    status = "verified frozen navigation target; scope and utility pending"
    prefix = "Frozen local documentation target: "
    for path, lines, claim, category, evidence, review in claims:
        if review != status:
            continue
        match = re.match(r"^(?:- |\| )\[[^\]]+\]\(([^()\s]+\.md)\)", claim)
        if category != "restates_code" or not lines.isdecimal() or not match:
            raise ValueError(f"Invalid navigation evidence claim: {path}:{lines}")
        link = match.group(1)
        if ":" in link or link.startswith("/"):
            raise ValueError(f"Invalid relative navigation target: {path}:{lines}")
        target = posixpath.normpath(posixpath.join(posixpath.dirname(path), link))
        source_lines = by_blob[source_blobs[path]][4]
        number = int(lines)
        if number < 1 or number > len(source_lines) or source_lines[number - 1].decode("utf-8").strip() != claim:
            raise ValueError(f"Navigation evidence does not match frozen source: {path}:{lines}")
        if target not in source_blobs or target.startswith("../") or evidence != prefix + target:
            raise ValueError(f"Navigation evidence target does not exist: {path}:{lines}")
        verified += 1
    return verified


def baseline_range_report(root, inventory, claims, baseline, structure=()):
    by_blob = {}
    paths = {row[0]: row for row in inventory}
    reviewed = reviewed_structure_by_path(inventory, structure)
    spans = {}
    for path, lines, *_ in claims:
        spans.setdefault(path, set()).update(lines.split(","))
    result = subprocess.run(
        ["git", "-C", str(root), "cat-file", "--batch"],
        input="".join(blob + "\n" for blob in sorted({row[2] for row in inventory})).encode(),
        stdout=subprocess.PIPE,
        check=True,
    )
    from io import BytesIO

    stream = BytesIO(result.stdout)
    while header := stream.readline():
        fields = header.decode("ascii").strip().split()
        if len(fields) != 3 or fields[1] != "blob":
            raise ValueError(f"Missing frozen blob: {fields}")
        blob, _, size = fields
        data = stream.read(int(size))
        if len(data) != int(size) or stream.read(1) != b"\n":
            raise ValueError(f"Truncated frozen blob: {blob}")
        lines = data.splitlines()
        by_blob[blob] = (len(data), len(lines), {i for i, line in enumerate(lines, 1) if line.strip()}, structural_line_numbers(lines), lines)
    tree = subprocess.check_output(
        ["git", "-C", str(root), "ls-tree", "-rz", "--full-tree", baseline]
    )
    source_blobs = {}
    for entry in tree.split(b"\0"):
        if not entry:
            continue
        metadata, path = entry.split(b"\t", 1)
        _, kind, blob = metadata.decode("ascii").split()
        if kind == "blob":
            source_blobs[path.decode("utf-8")] = blob
    invalid = []
    coverage = []
    for path, row in paths.items():
        size, count, nonblank, structural, source_lines = by_blob[row[2]]
        if source_blobs.get(path) != row[2] or size != int(row[1]):
            raise ValueError(f"Frozen source identity or byte size mismatch: {path}")
        for span in sorted(spans.get(path, set())):
            end = int(span.rsplit("-", 1)[-1])
            if end > count:
                invalid.append({"path": path, "range": span, "source_lines": count})
        if row[5] != "preserved_non_prose":
            path_spans = spans.get(path, set())
            verified = verified_structure_lines(path, source_lines, path_spans, reviewed.get(path, {}))
            if verified & structural:
                raise ValueError(f"Structural review duplicates automatic formatting classification: {path}")
            coverage.append({"path": path, **claim_line_coverage(nonblank, path_spans),
                             **uncovered_review_queue(nonblank, path_spans, structural | verified),
                             "explicitly_reviewed_structure_lines": len(verified)})
    totals = {key: sum(item[key] for item in coverage) for key in
              ("nonblank_lines", "covered_nonblank_lines", "uncovered_nonblank_lines",
               "uncovered_formatting_lines", "uncovered_review_candidate_lines", "explicitly_reviewed_structure_lines")}
    return {"frozen_files_checked": len(paths), "unique_blobs_checked": len(by_blob),
            "verified_frozen_navigation_targets": verified_navigation_targets(claims, source_blobs, by_blob),
            "out_of_bounds_ranges": invalid,
            "claim_line_coverage": {**totals,
                                    "files_with_uncovered_lines": sum(item["uncovered_nonblank_lines"] > 0 for item in coverage),
                                    "files_with_review_candidates": sum(item["uncovered_review_candidate_lines"] > 0 for item in coverage),
                                    "uncovered_by_file": sorted((item for item in coverage if item["uncovered_nonblank_lines"]),
                                                                key=lambda item: (-item["uncovered_review_candidate_lines"], -item["uncovered_nonblank_lines"], item["path"]))}}


def validate_frozen_totals(report, expected):
    for key, source in (
        ("candidate_files", "candidate_files"),
        ("candidate_bytes", "bytes"),
        ("identical_blob_groups", "identical_blob_groups"),
        ("redundant_blob_instances", "redundant_blob_instances"),
        ("redundant_blob_bytes", "redundant_blob_bytes"),
        ("preserved_non_prose_files", "preserved_non_prose_files"),
        ("preserved_non_prose_bytes", "preserved_non_prose_bytes"),
    ):
        if report[key] != expected[source]:
            raise ValueError(f"Frozen inventory total mismatch: {key}: {report[key]} != {expected[source]}")


def main():
    root = pathlib.Path(__file__).resolve().parents[2] / "audits"
    inventory = load(root / "agent-context-inventory.tsv", INVENTORY_HEADER)
    claims = load(root / "agent-context-claims.tsv", CLAIM_HEADER)
    claims.extend(load(root / "agent-context-claims-routing.tsv", CLAIM_HEADER))
    report = validate(inventory, claims)
    protocol = json.loads((root / "agent-context-preregistration.json").read_text(encoding="utf-8"))
    validate_frozen_totals(report, protocol["inventory"])
    if len(sys.argv) > 1:
        if len(sys.argv) != 3 or sys.argv[1] != "--baseline":
            raise ValueError("Usage: check-agent-context-ledger.py [--baseline COMMIT]")
        if sys.argv[2] != protocol["baseline"]:
            raise ValueError("Baseline must match the preregistered source commit")
        structure = load(root / "agent-context-structure.tsv", STRUCTURE_HEADER)
        report["baseline_range_audit"] = baseline_range_report(root.parent, inventory, claims, sys.argv[2], structure)
    print(json.dumps(report, indent=2))
    if report.get("baseline_range_audit", {}).get("out_of_bounds_ranges"):
        raise ValueError("Frozen claim source ranges exceed original source line counts")


if __name__ == "__main__":
    try:
        main()
    except ValueError as error:
        print(error, file=sys.stderr)
        sys.exit(1)
