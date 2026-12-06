#!/usr/bin/env python3
import importlib.util
import json
import os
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
        self.add("vouchers", ["Vouchers"])
        self.add("filament-authz", ["FilamentAuthz", "FilamentAuthzScoped"])
        self.add("base", ["Base"])
        self.add("dependent", ["Dependent"], require={"aiarmada/base": "*"})
        self.add("transitive", ["Transitive"], require_dev={"aiarmada/dependent": "*"})

    def tearDown(self):
        os.chdir(self.original)
        self.temp.cleanup()

    def add(self, slug, directories, require=None, require_dev=None):
        manifest = Path("packages") / slug / "composer.json"
        manifest.parent.mkdir(parents=True, exist_ok=True)
        manifest.write_text(json.dumps({"name": "aiarmada/" + slug, "require": require or {},
                                       "require-dev": require_dev or {}}))
        for directory in directories:
            path = Path("tests/src") / directory / "SampleTest.php"
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()

    def scope(self, files=None, **overrides):
        env = {"EVENT_NAME": "pull_request", "CORE": "false", "RUN_FULL_SUITE": "false",
               "FULL_SHARDS": "6", "CHANGED_FILES": json.dumps(files or [])}
        env.update(overrides)
        with patch.dict(os.environ, env, clear=True):
            return resolver.resolve()

    def test_leaf_and_scoped_directories(self):
        leaf = self.scope(["packages/vouchers/src/Foo.php"])
        self.assertEqual(leaf["mode"], "affected")
        self.assertEqual(leaf["pest_shards"], [1])
        scoped = self.scope(["packages/filament-authz/src/Bar.php"])
        self.assertEqual(scoped["affected_test_paths"], ["tests/src/FilamentAuthz", "tests/src/FilamentAuthzScoped"])

    def test_reverse_dependencies_and_test_only_scope(self):
        expected = ["base", "dependent", "transitive"]
        self.assertEqual(self.scope(["packages/base/src/Foo.php"])["affected_packages"], expected)
        self.assertEqual(self.scope(["tests/src/Base/SampleTest.php"])["affected_packages"], expected)

    def test_full_and_empty(self):
        for override in ({"CORE": "true"}, {"EVENT_NAME": "push"}, {"RUN_FULL_SUITE": "true"}):
            scope = self.scope(**override)
            self.assertEqual(scope["mode"], "full")
            self.assertEqual(scope["pest_shards"], list(range(1, 7)))
            self.assertEqual(scope["affected_packages"], "all")
        self.assertEqual(self.scope()["pest_shards"], [])
        self.assertEqual(self.scope(["packages/deleted/src/Foo.php"])["mode"], "full-unmapped")

    def test_threshold(self):
        for i in range(7):
            self.add("extra-" + str(i), ["Extra" + str(i)])
        files = [str(p) for p in Path("packages").glob("*/composer.json")]
        self.assertEqual(self.scope(files)["mode"], "full-threshold")
        self.assertEqual(self.scope(files[:4])["pest_shards"], [1, 2, 3])

    def test_junit_merge_and_configuration(self):
        path = Path("timings.json")
        path.write_text(json.dumps({"tests/src/Base/SampleTest.php": 2.0, "unobserved": 4.0}))
        Path("junit.xml").write_text('<testsuites><testsuite file="/runner/tests/src/Base/SampleTest.php" time="5"><testcase file="/runner/tests/src/Base/SampleTest.php" time="5"/></testsuite></testsuites>')
        sharder.merge(path, "junit.xml")
        self.assertEqual(sharder.load(path), {"tests/src/Base/SampleTest.php": 5.0, "unobserved": 4.0})
        Path("phpunit.xml").write_text('<phpunit bootstrap="vendor/autoload.php"><testsuites><testsuite name="Commerce"><directory>tests/src</directory></testsuite></testsuites></phpunit>')
        files = sharder.select(path, 1, 1, "all")
        sharder.configuration(Path("shard.xml"), files)
        self.assertEqual([n.text for n in ET.parse("shard.xml").findall("./testsuites/testsuite/file")], files)


class RepositoryPartitionTest(unittest.TestCase):
    def test_full_partition_is_disjoint_and_complete(self):
        expected = {p.as_posix() for p in Path("tests/src").rglob("*Test.php") if p.is_file()}
        self.assertTrue(expected)
        self.assertFalse(list(Path("tests/src").rglob("*.phpt")), "Review sharding for PHPT files")
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "timings.json"
            all_shards = [sharder.select(path, i, 6, "all") for i in range(1, 7)]
            flattened = [file for shard in all_shards for file in shard]
            self.assertEqual(len(flattened), len(set(flattened)))
            self.assertEqual(set(flattened), expected)
            self.assertEqual(all_shards, [sharder.select(path, i, 6, "all") for i in range(1, 7)])
            print(f"Verified {len(expected)} test files across six disjoint shards")


if __name__ == "__main__":
    unittest.main()
