#!/usr/bin/env python3
import importlib.util
import json
import os
import subprocess
import tempfile
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path
from unittest.mock import patch


def module(name):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).resolve().with_name(name + ".py"))
    result = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(result)
    return result


resolver = module("resolve-affected-packages")
sharder = module("shard-pest-by-timing")


class SelectionTest(unittest.TestCase):
    def setUp(self):
        self.original = Path.cwd()
        self.temp = tempfile.TemporaryDirectory()
        os.chdir(self.temp.name)
        Path("pint.json").write_text(json.dumps({"notPath": ["demo", "docs", "resources/boost", "vendor"]}))
        self.add("vouchers", ["Vouchers"])
        self.add("filament-authz", ["FilamentAuthz", "FilamentAuthzScoped"])
        self.add("base", ["Base"])
        self.add("dependent", ["Dependent"], require={"aiarmada/base": "*"})
        self.add("transitive", ["Transitive"], require_dev={"aiarmada/dependent": "*"})
        self.add("optional-consumer", ["OptionalConsumer"])
        src = Path("packages/optional-consumer/src/Hook.php")
        src.parent.mkdir(parents=True, exist_ok=True)
        src.write_text("<?php\nuse AIArmada\\Vouchers\\Coupon;\n")

        # Non-conventional engine test dir importing Vouchers namespace.
        engine_test = Path("tests/src/VouchersEngine/EngineTest.php")
        engine_test.parent.mkdir(parents=True, exist_ok=True)
        engine_test.write_text("<?php\nuse AIArmada\\Vouchers\\Coupon;\n")

        # Non-test fixture directory should not count as a test directory.
        fixture = Path("tests/src/Fixtures/User.php")
        fixture.parent.mkdir(parents=True, exist_ok=True)
        fixture.write_text("<?php\nclass User {}\n")

    def tearDown(self):
        os.chdir(self.original)
        self.temp.cleanup()

    def add(self, slug, directories, require=None, require_dev=None):
        studly = "".join(part.capitalize() for part in slug.split("-"))
        manifest = Path("packages") / slug / "composer.json"
        manifest.parent.mkdir(parents=True, exist_ok=True)
        manifest.write_text(json.dumps({
            "name": "aiarmada/" + slug,
            "require": require or {},
            "require-dev": require_dev or {},
            "autoload": {"psr-4": {f"AIArmada\\{studly}\\": "src/"}},
        }))
        for directory in directories:
            path = Path("tests/src") / directory / "SampleTest.php"
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()

    def scope(self, files=None, php_files=None, **overrides):
        env = {
            "EVENT_NAME": "pull_request",
            "CORE": "false",
            "RUN_FULL_SUITE": "false",
            "FULL_SHARDS": "8",
            "TARGET_SHARD_CPU": "240",
            "CHANGED_FILES": json.dumps(files or []),
            "CHANGED_PHP_FILES": json.dumps(php_files or []),
        }
        env.update(overrides)
        with patch.dict(os.environ, env, clear=True):
            return resolver.resolve()

    def test_leaf_scoped_and_non_conventional_directories(self):
        vouchers_file = Path("packages/vouchers/src/Foo.php")
        vouchers_file.parent.mkdir(parents=True, exist_ok=True)
        vouchers_file.write_text("<?php\n")
        blade_file = Path("packages/vouchers/resources/views/card.blade.php")
        blade_file.parent.mkdir(parents=True, exist_ok=True)
        blade_file.write_text("<div></div>\n")

        res = self.scope(
            ["packages/vouchers/src/Foo.php", "packages/vouchers/resources/views/card.blade.php"],
            ["packages/vouchers/src/Foo.php", "packages/vouchers/resources/views/card.blade.php"],
        )
        self.assertEqual(res["mode"], "affected")
        self.assertEqual(res["affected_packages"], ["optional-consumer", "vouchers"])
        self.assertEqual(
            res["affected_test_paths"],
            ["tests/src/OptionalConsumer", "tests/src/Vouchers", "tests/src/VouchersEngine"],
        )
        self.assertEqual(res["pint_scope"], "files")
        self.assertEqual(res["pint_files"], ["packages/vouchers/src/Foo.php"])
        self.assertEqual(res["rector_scope"], "files")
        self.assertEqual(res["rector_files"], ["packages/vouchers/src/Foo.php"])

        scoped = self.scope(["packages/filament-authz/src/Bar.php"])
        self.assertEqual(scoped["affected_test_paths"], ["tests/src/FilamentAuthz", "tests/src/FilamentAuthzScoped"])

    def test_reverse_dependencies_and_test_only_scope(self):
        expected = ["base", "dependent", "transitive"]
        self.assertEqual(self.scope(["packages/base/src/Foo.php"])["affected_packages"], expected)
        self.assertEqual(self.scope(["tests/src/Base/SampleTest.php"])["affected_packages"], expected)
        # Test-only change in Vouchers does not trigger 1-hop optional src consumers.
        self.assertEqual(self.scope(["tests/src/Vouchers/SampleTest.php"])["affected_packages"], ["vouchers"])

    def test_lint_exclusions_and_empty_selections(self):
        boost_php = Path("packages/vouchers/resources/boost/snippet.php")
        boost_php.parent.mkdir(parents=True, exist_ok=True)
        boost_php.write_text("<?php\n")
        res = self.scope(
            ["packages/vouchers/resources/boost/snippet.php"],
            ["packages/vouchers/resources/boost/snippet.php", "packages/vouchers/src/Deleted.php"],
        )
        self.assertEqual(res["pint_scope"], "skip")
        self.assertEqual(res["pint_files"], [])
        self.assertEqual(res["rector_scope"], "files")
        self.assertEqual(res["rector_files"], ["packages/vouchers/resources/boost/snippet.php"])

    def test_full_scale_geography_test_scope(self):
        self.add("addressing", ["Addressing"])
        full_scale = Path("tests/FullScale/Addressing/PhilippinesFullScaleSeedTest.php")
        full_scale.parent.mkdir(parents=True, exist_ok=True)
        full_scale.write_text("<?php\n")

        only_full_scale = self.scope([full_scale.as_posix()], [full_scale.as_posix()])
        self.assertEqual(only_full_scale["mode"], "none")
        self.assertEqual(only_full_scale["affected_packages"], [])
        self.assertEqual(only_full_scale["pest_shards"], [])
        self.assertEqual(only_full_scale["pint_scope"], "files")
        self.assertEqual(only_full_scale["pint_files"], [full_scale.as_posix()])
        self.assertEqual(only_full_scale["rector_scope"], "files")
        self.assertEqual(only_full_scale["rector_files"], [full_scale.as_posix()])

        # Unknown tests/FullScale files without a dedicated CI job must still fail closed.
        unknown = self.scope(["tests/FullScale/Other/UnknownTest.php"])
        self.assertEqual(unknown["mode"], "full-unmapped")

    def test_full_empty_and_unmapped_modes(self):
        for override in ({"CORE": "true"}, {"EVENT_NAME": "push"}, {"RUN_FULL_SUITE": "true"}):
            scope = self.scope(**override)
            self.assertEqual(scope["mode"], "full")
            self.assertEqual(scope["pest_shards"], list(range(1, 9)))
            self.assertEqual(scope["affected_packages"], "all")
            self.assertEqual(scope["pint_scope"], "full")
            self.assertEqual(scope["rector_scope"], "full")
        self.assertEqual(self.scope()["pest_shards"], [])
        self.assertEqual(self.scope(["packages/deleted/src/Foo.php"])["mode"], "full-unmapped")
        self.assertEqual(self.scope(["tests/src/Fixtures/User.php"])["mode"], "full-unmapped")

    def test_duration_based_shard_sizing_and_threshold(self):
        # Populate heavy timings for vouchers across 5 test files (total 602s -> 3 shards at 240s target).
        timings = {
            "tests/src/Vouchers/SampleTest.php": 1.0,
            "tests/src/VouchersEngine/EngineTest.php": 1.0,
        }
        for idx in range(5):
            test_file = Path(f"tests/src/Vouchers/Heavy{idx}Test.php")
            test_file.write_text("<?php\n")
            timings[test_file.as_posix()] = 120.0
        # Add enough other tests so vouchers doesn't trip the 55% CPU threshold.
        for idx in range(18):
            self.add(f"extra-{idx}", [f"Extra{idx}"])
            timings[f"tests/src/Extra{idx}/SampleTest.php"] = 100.0
        Path("var/cache").mkdir(parents=True, exist_ok=True)
        Path("var/cache/pest-timings.json").write_text(json.dumps(timings))

        heavy = self.scope(["tests/src/Vouchers/Heavy0Test.php"])
        self.assertEqual(heavy["mode"], "affected")
        self.assertEqual(heavy["pest_shards"], [1, 2, 3])

        all_manifests = [str(p) for p in Path("packages").glob("*/composer.json")]
        self.assertEqual(self.scope(all_manifests)["mode"], "full-threshold")

    def test_junit_merge_seed_fallback_ordering_and_configuration(self):
        Path("tests/.pest").mkdir(parents=True, exist_ok=True)
        Path("tests/.pest/shards.json").write_text(json.dumps({
            "timings": {
                "Tests\\src\\Base\\SampleTest": 9.0,
                "Tests\\src\\Vouchers\\SampleTest": 50.0,
                "AIArmada\\Commerce\\Tests\\Dependent\\SampleTest": 25.0,
            }
        }))
        path = Path("timings.json")
        path.write_text(json.dumps({"tests/src/Base/SampleTest.php": 2.0, "unobserved": 4.0}))
        Path("junit.xml").write_text(
            '<testsuites>'
            '<testsuite file="/runner/tests/src/Base/SampleTest.php" time="5">'
            '<testcase file="/runner/tests/src/Base/SampleTest.php::t1" time="5"/>'
            '</testsuite>'
            '<testsuite name="AIArmada\\Commerce\\Tests\\Dependent\\SampleTest" '
            'file="Sample (AIArmada\\Commerce\\Tests\\Dependent\\Sample)" time="11.5"/>'
            '</testsuites>'
        )
        sharder.merge(path, "junit.xml")
        self.assertEqual(
            sharder.load(path),
            {
                "tests/src/Base/SampleTest.php": 5.0,
                "tests/src/Dependent/SampleTest.php": 11.5,
                "unobserved": 4.0,
            },
        )
        Path("phpunit.xml").write_text(
            '<phpunit bootstrap="vendor/autoload.php"><testsuites>'
            '<testsuite name="Commerce"><directory>tests/src</directory></testsuite>'
            '</testsuites></phpunit>'
        )
        files = sharder.select(path, 1, 1, "all")
        # Slowest file from shards.json seed (50s) must be scheduled first.
        self.assertEqual(files[0], "tests/src/Vouchers/SampleTest.php")
        self.assertEqual(files[1], "tests/src/Dependent/SampleTest.php")
        sharder.configuration(Path("shard.xml"), files)
        self.assertEqual([n.text for n in ET.parse("shard.xml").findall("./testsuites/testsuite/file")], files)


class RepositoryPartitionTest(unittest.TestCase):
    def test_full_partition_is_disjoint_complete_and_slowest_first(self):
        expected = {p.as_posix() for p in Path("tests/src").rglob("*Test.php") if p.is_file()}
        self.assertTrue(expected)
        isolated = sharder.isolated_test_files()
        self.assertTrue(isolated.issubset(expected))
        for suite in sharder.isolated_engine_suites("all"):
            path = Path(suite)
            self.assertTrue(path.is_file() or any(path.rglob("*Test.php")), suite)
        workflow = Path(".github/workflows/ci.yml").read_text()
        for command in ("isolated-rewards", "isolated-engines", "isolated-spatial"):
            self.assertIn(command, workflow)
        self.assertEqual(
            set(sharder.isolated_engine_suites('["affiliates", "addressing"]')),
            {"tests/src/Affiliates/Engine", "tests/src/AffiliateCashPosting", "tests/src/Addressing/Postgres/ReseedingTest.php"},
        )
        self.assertEqual(sharder.isolated_engine_suites('["vouchers"]'), [])
        self.assertFalse(list(Path("tests/src").rglob("*.phpt")), "Review sharding for PHPT files")
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "timings.json"
            all_shards = [sharder.select(path, i, 8, "all") for i in range(1, 9)]
            flattened = [file for shard in all_shards for file in shard]
            self.assertEqual(len(flattened), len(set(flattened)))
            self.assertTrue(set(flattened).isdisjoint(isolated))
            self.assertEqual(set(flattened) | isolated, expected)
            self.assertEqual(all_shards, [sharder.select(path, i, 8, "all") for i in range(1, 9)])
            # Verify shards.json seed placed the slowest files at the head of shards.
            timings = sharder.load_effective(path)
            for shard in all_shards:
                weights = [timings.get(f, 0.0) for f in shard]
                self.assertGreaterEqual(weights[0], weights[-1])
            print(f"Verified {len(expected)} test files across eight disjoint, seeded, longest-first shards and dedicated PostgreSQL integration")

    def test_isolated_consumer_jobs_run_for_each_covered_package(self):
        workflow = Path('.github/workflows/ci.yml').read_text()
        for output, packages in (
            ('consumer_proof_needed', ('commerce-support', 'chip', 'jnt', 'shipping', 'seating', 'ticketing')),
            ('postgres_needed', ('shipping',)),
        ):
            line = next(line for line in workflow.splitlines() if line.strip().startswith(output + '=$(jq -r '))
            expression = line.split("'", 2)[1]
            for affected in ([package] for package in packages):
                result = subprocess.run(['jq', '-r', expression], input=json.dumps({'affected_packages': affected}), text=True, capture_output=True, check=True)
                self.assertEqual(result.stdout.strip(), 'true', (output, affected))
            for affected in ('all', [], ['vouchers']):
                result = subprocess.run(['jq', '-r', expression], input=json.dumps({'affected_packages': affected}), text=True, capture_output=True, check=True)
                self.assertEqual(result.stdout.strip(), 'true' if affected == 'all' else 'false')
        self.assertIn("needs.changes.outputs.consumer_proof_needed == 'true'", workflow)
        self.assertIn("needs.changes.outputs.postgres_needed == 'true'", workflow)

    def test_real_pdf_tests_have_mandatory_dedicated_execution(self):
        workflow = Path(".github/workflows/ci.yml").read_text()
        self.assertIn("--exclude-group=affiliate-pdf --fail-on-skipped --fail-on-risky", workflow)
        for path in (
            "tests/src/Affiliates/Unit/SpatieTaxWorksheetWriterTest.php",
            "tests/src/FilamentAffiliates/Unit/PayoutExportServiceTest.php",
        ):
            self.assertEqual(Path(path).read_text().count("->group('affiliate-pdf')"), 1)
            self.assertIn(f"--fail-on-skipped --fail-on-risky --group=affiliate-pdf {path}", workflow)
        self.assertNotIn("AFFILIATE_REAL_PDF_TEST", workflow)

    def test_repository_non_conventional_dirs_map_to_real_packages(self):
        with patch.dict(
            os.environ,
            {
                "EVENT_NAME": "pull_request",
                "CORE": "false",
                "RUN_FULL_SUITE": "false",
                "FULL_SHARDS": "8",
                "CHANGED_FILES": json.dumps(["packages/filament-vouchers/src/FilamentVouchersServiceProvider.php"]),
                "CHANGED_PHP_FILES": json.dumps(["packages/filament-vouchers/src/FilamentVouchersServiceProvider.php"]),
            },
            clear=True,
        ):
            res = resolver.resolve()
            self.assertEqual(res["mode"], "affected")
            self.assertIn("tests/src/VouchersEngine", res["affected_test_paths"])
            self.assertIn("tests/src/FilamentVouchers", res["affected_test_paths"])


if __name__ == "__main__":
    unittest.main()
