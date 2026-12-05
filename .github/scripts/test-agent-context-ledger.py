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

    def test_coverage_does_not_count_out_of_bounds_lines(self):
        self.assertEqual(ledger.claim_line_coverage({1, 2}, {"1-9"})["covered_nonblank_lines"], 2)


if __name__ == "__main__":
    unittest.main()
