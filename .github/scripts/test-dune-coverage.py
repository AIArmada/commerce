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
