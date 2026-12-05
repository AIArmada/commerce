import json
import pathlib
import shutil
import subprocess
import tempfile
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[2]
WRAPPERS = sorted(ROOT.glob("packages/*/tools/arch-writes.php"))
FAKE_PHPSTAN = """<?php
$index = array_search('-c', $argv, true);
echo json_encode([
    'arguments' => array_slice($argv, 1),
    'cwd' => getcwd(),
    'config' => $index === false ? null : file_get_contents($argv[$index + 1]),
], JSON_THROW_ON_ERROR);
exit((int) getenv('DUNE_PROBE_EXIT'));
"""


class WrapperExecutionTests(unittest.TestCase):
    def invoke(self, package, exit_code=0):
        import os

        return subprocess.run(
            ["php", str(package / "tools/arch-writes.php")],
            cwd=package,
            env={**os.environ, "DUNE_PROBE_EXIT": str(exit_code)},
            capture_output=True,
            text=True,
            timeout=10,
        )

    def test_all_package_wrappers(self):
        self.assertTrue(WRAPPERS, "No package PHPStan wrappers found")
        for wrapper in WRAPPERS:
            name = wrapper.parents[1].name
            with self.subTest(package=name), tempfile.TemporaryDirectory(prefix="dune wrapper ") as tmp:
                root = pathlib.Path(tmp)
                package = root / "packages" / name
                tools = package / "tools"
                tools.mkdir(parents=True)
                shutil.copyfile(wrapper, tools / wrapper.name)
                config = tools / "package-phpstan.neon"
                config.write_text("parameters:\n    customRulesetUsed: true\n", encoding="utf-8")
                rule = tools / "Architecture/PackageOwnedWriteRule.php"
                rule.parent.mkdir()
                rule.touch()
                (package / "config").mkdir()
                (package / "src").mkdir()

                missing = self.invoke(package)
                self.assertEqual(missing.returncode, 2, missing.stdout + missing.stderr)
                self.assertTrue(missing.stderr.strip())

                for vendor_root in (root, package):
                    vendor = vendor_root / "vendor"
                    binary = vendor / "bin/phpstan"
                    binary.parent.mkdir(parents=True)
                    binary.write_text(FAKE_PHPSTAN, encoding="utf-8")
                    (vendor / "autoload.php").touch()
                    for exit_code in (0, 7):
                        with self.subTest(vendor_root=vendor_root.name, exit_code=exit_code):
                            result = self.invoke(package, exit_code)
                            self.assertEqual(result.returncode, exit_code, result.stdout + result.stderr)
                            self.assertEqual(result.stderr, "")
                            observed = json.loads(result.stdout)
                            self.assertEqual(pathlib.Path(observed["cwd"]), vendor_root)
                            arguments = observed["arguments"]
                            self.assertEqual(arguments[:2], ["analyse", "-c"])
                            passed_config = pathlib.Path(arguments[2])
                            self.assertIn(arguments[3:], [
                                ["--autoload-file", str(rule), "--no-progress"],
                                [f"--autoload-file={rule}", "--no-progress"],
                            ])
                            if passed_config == config:
                                self.assertEqual(observed["config"], config.read_text(encoding="utf-8"))
                            else:
                                config_directory = package / ("src" if name == "filament-membership" else "config")
                                self.assertEqual(
                                    observed["config"],
                                    f"includes:\n    - '{config}'\nparameters:\n"
                                    f"    configDirectories:\n        - '{config_directory}'\n",
                                )
                                self.assertFalse(passed_config.exists(), "Leaked temporary PHPStan configuration")
                    shutil.rmtree(vendor)


if __name__ == "__main__":
    unittest.main()
