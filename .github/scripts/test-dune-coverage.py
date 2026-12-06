import importlib.util
import json
import pathlib
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("coverage", pathlib.Path(__file__).with_name("check-dune-coverage.py"))
coverage = importlib.util.module_from_spec(spec)
spec.loader.exec_module(coverage)


class DuneCoverageTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.package = pathlib.Path(self.temp.name) / "example"
        self.package.mkdir()
        for name in coverage.REQUIRED_FILES:
            path = self.package / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()
        (self.package / "tools/arch-writes.php").touch()
        self.config = {
            "schema": 1,
            "kind": "package",
            "layout": "single",
            "namespace": "Example",
            "sourceDir": "src",
            "antiSlop": dict.fromkeys(coverage.REQUIRED_ANTI_SLOP, True),
            "exceptions": [],
        }
        self.write_config(self.config)
        self.neon = """parameters:
    customRulesetUsed: true
    paths:
        - ../src
    tmpDir: ../../../build/phpstan-arch-example

services:
    -
        class: PackageArchitecture\\StaticAnalysis\\PackageOwnedWriteRule
        arguments:
            projectRoot: %currentWorkingDirectory%
        tags:
            - phpstan.rules.rule
"""
        self.write_neon(self.neon)
        self.manifest = {
            "autoload": {"psr-4": {"Example\\": "src/"}},
            "scripts": {
                "arch:boundaries": "@php tools/package-check.php",
                "arch:writes": ["@php tools/arch-writes.php"],
                "arch:check": ["@arch:boundaries", "@arch:writes"],
            },
        }

    def write_config(self, value):
        (self.package / "tools/architecture.json").write_text(json.dumps(value), encoding="utf-8")

    def write_neon(self, value):
        (self.package / "tools/package-phpstan.neon").write_text(value, encoding="utf-8")

    def test_complete_package(self):
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])

    def test_missing_or_invalid_scripts(self):
        for name in coverage.ARCH_SCRIPTS:
            for value in (None, [], "", [" "], [False], "'unterminated"):
                with self.subTest(name=name, value=value):
                    scripts = {**self.manifest["scripts"], name: value}
                    self.assertTrue(coverage.coverage_errors(self.package, {"scripts": scripts}))

    def test_real_invocations_required(self):
        for name, commands in (
            ("arch:boundaries", ["echo ok", "@php tools/package-check.php --diff-base=main", "@php tools/package-check.php || true"]),
            ("arch:writes", ["echo ok", "@php tools/arch-writes.php --skip", "@php ../../vendor/bin/phpstan analyse --no-progress"]),
            ("arch:check", [[], ["@arch:boundaries"], ["@arch:writes", "@arch:boundaries"]]),
        ):
            for command in commands:
                with self.subTest(name=name, command=command):
                    scripts = {**self.manifest["scripts"], name: command}
                    self.assertTrue(coverage.coverage_errors(self.package, {"scripts": scripts}))
        for suffix in ([], ["--debug"]):
            scripts = {**self.manifest["scripts"], "arch:writes": " ".join(coverage.DIRECT_WRITE + suffix)}
            self.assertEqual(coverage.coverage_errors(self.package, {**self.manifest, "scripts": scripts}), [])
        (self.package / "tools/arch-writes.php").unlink()
        self.assertTrue(coverage.coverage_errors(self.package, self.manifest))

    def test_repository_root_write_invocation(self):
        command = coverage.root_write_command(self.package)
        scripts = {**self.manifest["scripts"], "arch:writes": " ".join(command)}
        invocations, errors = coverage.architecture_invocations(self.package, scripts)
        self.assertEqual(errors, [])
        self.assertEqual(invocations["arch:writes"], (self.package.parent.parent, command[3:]))
        self.assertEqual(invocations["arch:boundaries"], (self.package, ["php", "tools/package-check.php"]))
        for altered in (
            " ".join(command) + " || true",
            " ".join(command).replace("packages/example/", "packages/other/"),
            " ".join(command).replace("cd ../..", "cd .."),
            " ".join(command).replace(" --no-progress", " --level=0"),
        ):
            with self.subTest(command=altered):
                self.assertTrue(coverage.coverage_errors(self.package, {"scripts": {**scripts, "arch:writes": altered}}))

    def test_missing_checker(self):
        for name in coverage.REQUIRED_FILES:
            with self.subTest(name=name):
                path = self.package / name
                path.unlink()
                self.assertIn(f"example: missing {name}", coverage.coverage_errors(self.package, self.manifest))
                path.touch()
                if name == "tools/architecture.json":
                    self.write_config(self.config)
                elif name == "tools/package-phpstan.neon":
                    self.write_neon(self.neon)

    def test_config_cannot_disable_checks(self):
        for key in coverage.REQUIRED_ANTI_SLOP:
            for value in (False, None, 1, "true"):
                with self.subTest(key=key, value=value):
                    self.write_config({**self.config, "antiSlop": {**self.config["antiSlop"], key: value}})
                    self.assertIn(f"example: architecture antiSlop.{key} must be true", coverage.coverage_errors(self.package, self.manifest))
        self.write_config({**self.config, "antiSlop": {}})
        self.assertEqual(len(coverage.coverage_errors(self.package, self.manifest)), len(coverage.REQUIRED_ANTI_SLOP))

    def test_config_cannot_redirect_scan_or_weaken_layout(self):
        for change in (
            {"schema": True}, {"kind": "application"}, {"sourceDir": "empty"},
            {"namespace": "Other"}, {"layout": "none"}, {"exceptions": {}},
        ):
            with self.subTest(change=change):
                self.write_config({**self.config, **change})
                self.assertTrue(coverage.coverage_errors(self.package, self.manifest))
        self.write_config(self.config)
        feature = self.package / "src/Features/Orders/feature.json"
        feature.parent.mkdir(parents=True)
        feature.touch()
        self.assertIn("example: feature manifests require modular architecture enforcement", coverage.coverage_errors(self.package, self.manifest))
        self.write_config({**self.config, "layout": "modular"})
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])

    def test_composer_src_directory_spelling(self):
        for value in ("src", "src/"):
            manifest = {**self.manifest, "autoload": {"psr-4": {"Example\\": value}}}
            self.assertEqual(coverage.coverage_errors(self.package, manifest), [])
        for value in ("src-other", "src/../other", ["src/"], None):
            manifest = {**self.manifest, "autoload": {"psr-4": {"Example\\": value}}}
            self.assertTrue(coverage.coverage_errors(self.package, manifest))

    def test_write_config_cannot_disable_rule(self):
        for value in (
            self.neon.replace("../src", "../empty"),
            self.neon.replace("phpstan.rules.rule", "other"),
            self.neon.replace("customRulesetUsed: true", "customRulesetUsed: false"),
            self.neon.replace("    customRulesetUsed: true\n", ""),
            self.neon.replace("    paths:\n        - ../src\n", ""),
            self.neon.replace("    paths:", "    paths:\n        - ../other"),
            self.neon.replace("    paths:", "    paths:\n        - ../src"),
            self.neon.replace("    paths:", "    excludePaths:\n        analyse:\n            - ../src/*\n    paths:"),
            self.neon.replace("    paths:", "    ignoreErrors:\n        - identifier: packageArchitecture.writeLocation\n    paths:"),
            self.neon.replace("    paths:", "    ignoreErrors: [.*]\n    paths:"),
            self.neon.replace("projectRoot: %currentWorkingDirectory%", "projectRoot: /tmp"),
            self.neon.replace("services:", "services:\n    - echo"),
            "includes:\n    - skip.neon\n" + self.neon,
            self.neon + "\nparameters:\n    paths: []\n",
        ):
            with self.subTest(value=value):
                self.write_neon(value)
                self.assertTrue(coverage.coverage_errors(self.package, self.manifest))

    def test_canonical_write_config_variants(self):
        for root in ("null", "%currentWorkingDirectory%/packages/example"):
            self.write_neon(self.neon.replace("%currentWorkingDirectory%", root))
            self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])
        self.write_neon(self.neon.replace("        arguments:\n            projectRoot: %currentWorkingDirectory%\n", ""))
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])
        self.write_neon(self.neon.replace("    paths:\n        - ../src", "    configDirectories:\n        - ../config\n    paths:\n        - ../src\n        - ../config").replace("\nservices:", "\nexpandRelativePaths:\n    - '[parameters][configDirectories][]'\n\nservices:"))
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])
        self.write_neon(self.neon.replace("    paths:", "    reportUnmatchedIgnoredErrors: false\n    ignoreErrors:\n        - identifier: 'larastan.noEnvCallsOutsideOfConfig'\n    excludePaths:\n        analyse:\n            - ../database/migrations/*\n            - ../src/Features/*/Database/Migrations/*\n    paths:"))
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])

    def test_exception_metadata(self):
        valid = {
            "rule": "feature-private",
            "file": "src/Features/Orders/Actions/PlaceOrder.php",
            "target": "Example\\\\Features\\\\Stock\\\\Actions\\\\ReserveStock",
            "reason": "temporary dependency",
            "owner": "orders",
            "expires": "2099-12-31",
        }
        self.write_config({**self.config, "exceptions": [valid]})
        self.assertEqual(coverage.coverage_errors(self.package, self.manifest), [])
        for field in valid:
            for value in (None, "", " ", 1):
                with self.subTest(field=field, value=value):
                    self.write_config({**self.config, "exceptions": [{**valid, field: value}]})
                    self.assertTrue(coverage.coverage_errors(self.package, self.manifest))
            with self.subTest(missing=field):
                self.write_config({**self.config, "exceptions": [{key: value for key, value in valid.items() if key != field}]})
                self.assertTrue(coverage.coverage_errors(self.package, self.manifest))
        for change in (
            {"rule": "banSleep"}, {"file": "src/*"}, {"target": "Example?"}, {"expires": "2000-01-01"},
            {"expires": "2099-02-29"}, {"expires": "20991231"}, {"expires": "2099-W01-1"},
            {"extra": "unknown"},
        ):
            with self.subTest(change=change):
                self.write_config({**self.config, "exceptions": [{**valid, **change}]})
                self.assertTrue(coverage.coverage_errors(self.package, self.manifest))
        for exceptions in ([valid, {**valid, "reason": "different"}], [None], ["ignore"], [[]]):
            with self.subTest(exceptions=exceptions):
                self.write_config({**self.config, "exceptions": exceptions})
                self.assertTrue(coverage.coverage_errors(self.package, self.manifest))

    def test_duplicate_architecture_json_keys(self):
        for source in (
            json.dumps(self.config)[:-1] + ', "exceptions": []}',
            json.dumps(self.config).replace('"banSleep": true', '"banSleep": false, "banSleep": true'),
        ):
            with self.subTest(source=source):
                (self.package / "tools/architecture.json").write_text(source, encoding="utf-8")
                self.assertTrue(any("duplicate architecture JSON key" in error for error in coverage.coverage_errors(self.package, self.manifest)))

    def test_invalid_config_json(self):
        (self.package / "tools/architecture.json").write_text("{", encoding="utf-8")
        self.assertTrue(coverage.coverage_errors(self.package, self.manifest))

    def test_metapackage_exception(self):
        package = pathlib.Path(self.temp.name) / "csuite"
        self.assertEqual(coverage.coverage_errors(package, {"type": "metapackage"}), [])
        self.assertTrue(coverage.coverage_errors(package, self.manifest))
        self.assertTrue(coverage.coverage_errors(package, {"type": "metapackage", **self.manifest}))
        self.assertTrue(coverage.coverage_errors(self.package, {"type": "metapackage"}))


if __name__ == "__main__":
    unittest.main()
