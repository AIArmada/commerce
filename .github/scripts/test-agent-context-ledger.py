import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location("ledger", pathlib.Path(__file__).with_name("check-agent-context-ledger.py"))
ledger = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ledger)


class FrozenTotalsTests(unittest.TestCase):
    def test_exact_frozen_totals(self):
        blob = "a" * 40
        inventory = [
            ["A.md", "5", blob, "agent-guidance", "2", "classified"],
            ["B.md", "5", blob, "agent-guidance", "2", "classified"],
        ]
        claims = [
            [path, "1", "claim", "restates_code", "source", "candidate"]
            for path in ("A.md", "B.md")
        ]
        report = ledger.validate(inventory, claims)
        expected = {
            "candidate_files": 2,
            "bytes": 10,
            "identical_blob_groups": 1,
            "redundant_blob_instances": 1,
            "redundant_blob_bytes": 5,
            "preserved_non_prose_files": 0,
            "preserved_non_prose_bytes": 0,
        }
        ledger.validate_frozen_totals(report, expected)
        for key in expected:
            with self.subTest(key=key):
                with self.assertRaisesRegex(ValueError, "Frozen inventory total mismatch"):
                    ledger.validate_frozen_totals(report, {**expected, key: expected[key] + 1})


class ClaimCoverageTests(unittest.TestCase):
    def test_overlapping_ranges_count_nonblank_lines_once(self):
        self.assertEqual(ledger.claim_line_coverage({1, 3, 4, 6, 8, 9}, {"1-4", "3-6"}), {
            "nonblank_lines": 6,
            "covered_nonblank_lines": 4,
            "uncovered_nonblank_lines": 2,
            "uncovered_ranges": ["8-9"],
        })

    def test_missing_claims_and_empty_source(self):
        self.assertEqual(ledger.claim_line_coverage({2, 4, 5, 7}, set())["uncovered_ranges"], ["2", "4-5", "7"])
        self.assertEqual(ledger.claim_line_coverage(set(), {"1-3"})["uncovered_nonblank_lines"], 0)

    def test_review_queue_preserves_headings_and_code_as_candidates(self):
        lines = [b"# Important rule", b"---", b"\x60\x60\x60php", b"assert(True)", b"\x60\x60\x60", b"", b"| Rule |", b"***", b"do not delete"]
        structural = ledger.structural_line_numbers(lines)
        self.assertEqual(structural, {2, 5, 8})
        self.assertEqual(ledger.uncovered_review_queue({1, 2, 3, 4, 5, 7, 8, 9}, {"3-4"}, structural), {
            "uncovered_formatting_lines": 3,
            "uncovered_review_candidate_lines": 3,
            "uncovered_review_candidate_ranges": ["1", "7", "9"],
        })

    def test_review_queue_ignores_already_covered_formatting(self):
        self.assertEqual(ledger.uncovered_review_queue({1, 2}, {"1"}, {1}), {
            "uncovered_formatting_lines": 0,
            "uncovered_review_candidate_lines": 1,
            "uncovered_review_candidate_ranges": ["2"],
        })

    def test_explicit_structure_requires_exact_frozen_text_and_no_claim_overlap(self):
        rows = [["A.md", "1", "# Reviewed heading", "Body classified separately"]]
        inventory = [["A.md", "16", "a" * 40, "agent-guidance", "1", "classified"]]
        review = ledger.reviewed_structure_by_path(inventory, rows)
        lines = [b"# Reviewed heading", b"Keep this instruction."]
        verified = ledger.verified_structure_lines("A.md", lines, {"2"}, review["A.md"])
        self.assertEqual(verified, {1})
        self.assertEqual(ledger.uncovered_review_queue({1, 2}, {"2"}, verified)["uncovered_review_candidate_lines"], 0)
        with self.assertRaisesRegex(ValueError, "does not match frozen source"):
            ledger.verified_structure_lines("A.md", [b"# Different heading"], set(), review["A.md"])
        with self.assertRaisesRegex(ValueError, "overlaps a claim"):
            ledger.verified_structure_lines("A.md", lines, {"1-2"}, review["A.md"])
        with self.assertRaisesRegex(ValueError, "Duplicate structural review"):
            ledger.reviewed_structure_by_path(inventory, rows + rows)
        with self.assertRaisesRegex(ValueError, "Invalid structural review path"):
            ledger.reviewed_structure_by_path(inventory, [["unknown.md", "1", "# Heading", "Reviewed"]])

    def test_navigation_evidence_requires_frozen_source_and_existing_relative_target(self):
        claim = "- [Usage](../docs/usage.md)"
        row = ["package/overview.md", "1", claim, "restates_code",
               "Frozen local documentation target: docs/usage.md",
               "verified frozen navigation target; scope and utility pending"]
        source = {"package/overview.md": "source", "docs/usage.md": "target"}
        blobs = {"source": (0, 1, {1}, set(), [claim.encode()])}
        self.assertEqual(ledger.verified_navigation_targets([row], source, blobs), 1)
        with self.assertRaisesRegex(ValueError, "target does not exist"):
            ledger.verified_navigation_targets([row], {"package/overview.md": "source"}, blobs)
        with self.assertRaisesRegex(ValueError, "does not match frozen source"):
            ledger.verified_navigation_targets([row], source, {"source": (0, 1, {1}, set(), [b"Changed text"])})
        with self.assertRaisesRegex(ValueError, "target does not exist"):
            ledger.verified_navigation_targets([[*row[:4], "Frozen local documentation target: wrong.md", row[5]]], source, blobs)

    def test_coverage_does_not_count_out_of_bounds_lines(self):
        self.assertEqual(ledger.claim_line_coverage({1, 2}, {"1-9"})["covered_nonblank_lines"], 2)


if __name__ == "__main__":
    unittest.main()
