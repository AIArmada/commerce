import hashlib
import json
import pathlib
import re
import shutil
import subprocess
import tempfile
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[2]
CATALOGS = sorted(ROOT.glob("packages/*/src/Platform/FeatureCatalog.php"))
RULES = sorted(ROOT.glob("packages/*/tools/Architecture/PackageOwnedWriteRule.php"))
NS = "DuneOwnershipProbe"
CONFIG = {
    "schema": 1,
    "kind": "package",
    "layout": "modular",
    "namespace": NS,
    "sourceDir": "src",
    "antiSlop": dict.fromkeys((
        "banAppImports",
        "banHostGlobalMutations",
        "banSleep",
        "banEnvOutsideConfig",
        "banModelUnguard",
        "banInlineSuppressions",
        "commentHygiene",
    ), True),
    "exceptions": [],
}


def write(root, path, source):
    file = root / path
    file.parent.mkdir(parents=True, exist_ok=True)
    file.write_text(source, encoding="utf-8")


def manifest(root, feature, owns):
    write(root, f"src/Features/{feature}/feature.json", json.dumps({
        "schema": 1, "name": feature, "owns": owns,
    }))


def source_class(root, path, body="", declaration="final class"):
    namespace, _, name = path.removeprefix("src/").removesuffix(".php").replace("/", "\\").rpartition("\\")
    write(root, path, f"<?php\nnamespace {NS}\\{namespace};\n{declaration} {name} {{\n{body}\n}}\n")


def writer(feature, name):
    return f"{NS}\\Features\\{feature}\\Actions\\{name}"


def install(root, catalog):
    (root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
    write(root, "tools/architecture.json", json.dumps(CONFIG))
    text = catalog.read_text(encoding="utf-8")
    text, count = re.subn(r"(?m)^namespace [^;]+;", lambda _: f"namespace {NS}\\Platform;", text)
    if count != 1:
        raise AssertionError(f"Missing canonical catalog namespace: {catalog}")
    write(root, "src/Platform/FeatureCatalog.php", text)
    for feature in ("Alpha", "Beta"):
        source_class(root, f"src/Features/{feature}/Actions/Write.php")
        manifest(root, feature, {f"table:{feature.lower()}": [writer(feature, "Write")]})


class ModularCatalogTests(unittest.TestCase):
    def invoke(self, checker, root, code):
        result = subprocess.run(
            ["php", str(checker), "--root=" + str(root), "--json"],
            cwd=ROOT, capture_output=True, text=True, timeout=20,
        )
        self.assertEqual(result.returncode, code, result.stdout + result.stderr)
        if code == 2:
            return result.stderr
        self.assertEqual(result.stderr, "")
        data = json.loads(result.stdout)
        self.assertEqual(data["layout"], "modular")
        self.assertEqual(data["namespace"], NS)
        self.assertEqual(set(data["features"]), {"Alpha", "Beta"})
        return data["findings"]

    def test_every_shipped_feature_catalog(self):
        self.assertTrue(CATALOGS, "No feature catalogs found")
        for catalog in CATALOGS:
            checker = catalog.parents[2] / "tools/package-check.php"
            with self.subTest(package=catalog.parents[2].name), tempfile.TemporaryDirectory(prefix="dune-catalog-") as tmp:
                root = pathlib.Path(tmp)
                install(root, catalog)
                source_class(root, "src/Features/Beta/Api/Receipt.php", declaration="final readonly class")
                source_class(root, "src/Features/Alpha/Actions/Write.php",
                             f"public function read(): \\{NS}\\Features\\Beta\\Api\\Receipt {{ throw new \\LogicException(); }}")
                self.assertEqual(self.invoke(checker, root, 0), [])

                source_class(root, "src/Features/Alpha/Actions/Write.php",
                             f"public function read(): \\{NS}\\Features\\Beta\\Actions\\Write {{ throw new \\LogicException(); }}")
                source_class(root, "src/Platform/Probe.php",
                             f"public function read(): \\{NS}\\Features\\Alpha\\Actions\\Write {{ throw new \\LogicException(); }}")
                source_class(root, "src/Drivers/Probe.php",
                             f"public function read(): \\{NS}\\Features\\Beta\\Api\\Receipt {{ throw new \\LogicException(); }}")
                findings = self.invoke(checker, root, 1)
                observed = {(row["file"], row["rule"]) for row in findings}
                expected = {
                    ("src/Features/Alpha/Actions/Write.php", "feature-private"),
                    ("src/Platform/Probe.php", "layer-direction"),
                    ("src/Drivers/Probe.php", "layer-direction"),
                }
                self.assertTrue(expected <= observed, expected - observed)

                for owns, message in (
                    ({"table:alpha": [writer("Beta", "Write")]}, "Duplicate owner"),
                    ({"table:beta": [writer("Alpha", "Write")]}, "must live under"),
                    ({"table:beta": [writer("Beta", "Missing")]}, "not found"),
                    ({"table:beta": []}, "non-empty unique list"),
                    ({"table:beta": [writer("Beta", "Write")] * 2}, "non-empty unique list"),
                ):
                    with self.subTest(owns=owns):
                        manifest(root, "Beta", owns)
                        self.assertIn(message, self.invoke(checker, root, 2))
                (root / "src/Features/Beta/feature.json").unlink()
                self.assertIn("Missing feature manifest", self.invoke(checker, root, 2))


class PhpstanOwnershipTests(unittest.TestCase):
    def analyse(self, root, rule, expected):
        target = root / "tools/Architecture/PackageOwnedWriteRule.php"
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(rule, target)
        constructor = "" if "public function __construct()" in rule.read_text(encoding="utf-8") else (
            "        arguments:\n            projectRoot: %currentWorkingDirectory%\n"
        )
        write(root, "tools/probe.neon", (
            "parameters:\n    customRulesetUsed: true\n    paths:\n        - ../src\n"
            "    tmpDir: ../cache\n"
            "services:\n    -\n        class: PackageArchitecture\\StaticAnalysis\\PackageOwnedWriteRule\n"
            + constructor + "        tags:\n            - phpstan.rules.rule\n"
        ))
        result = subprocess.run([
            "php", str(ROOT / "vendor/bin/phpstan"), "analyse", "-c", str(root / "tools/probe.neon"),
            "--autoload-file=" + str(target), "--no-progress", "--error-format=json",
        ], cwd=root, capture_output=True, text=True, timeout=90)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        data = json.loads(result.stdout)
        self.assertEqual(data["errors"], [], data)
        observed = {
            (pathlib.Path(file).relative_to(root).as_posix(), row.get("identifier"))
            for file, group in data["files"].items() for row in group["messages"]
        }
        self.assertEqual(observed, expected, data)

    def test_every_distinct_write_rule(self):
        self.assertTrue(RULES, "No write rules found")
        self.assertTrue(CATALOGS, "No feature catalogs found")
        groups = {}
        for rule in RULES:
            groups.setdefault(hashlib.sha256(rule.read_bytes()).hexdigest(), []).append(rule)
        for rules in groups.values():
            rule = rules[0]
            print(f"PHPStan ownership probe: {rule.relative_to(ROOT)} ({len(rules)} identical package copies)", flush=True)
            with self.subTest(rule=rule.relative_to(ROOT)), tempfile.TemporaryDirectory(prefix="dune-write-") as tmp:
                root = pathlib.Path(tmp)
                install(root, CATALOGS[0])
                source_class(root, "src/Features/Alpha/Actions/Write.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('alpha')->delete(); }")
                source_class(root, "src/Features/Beta/Actions/Write.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('beta')->delete(); }")
                source_class(root, "src/Features/Alpha/Actions/ForeignWrite.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('beta')->delete(); }")
                source_class(root, "src/Features/Alpha/Actions/Unlisted.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('alpha')->delete(); }")
                source_class(root, "src/EntryPoints/Read.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('alpha')->get(); }")
                source_class(root, "src/EntryPoints/Write.php",
                             r"public function run(\Illuminate\Contracts\Cache\Repository $cache): void { $cache->put('probe', 1); }")
                source_class(root, "src/Features/Alpha/Actions/DynamicWrite.php",
                             r"public function run(\Illuminate\Database\Query\Builder $query): void { $query->delete(); }")
                source_class(root, "src/Features/Alpha/Actions/DynamicUnlisted.php",
                             r"public function run(\Illuminate\Database\Query\Builder $query): void { $query->delete(); }")
                source_class(root, "src/Features/Alpha/Actions/CacheWrite.php",
                             r"public function run(\Illuminate\Contracts\Cache\Repository $cache): void { $cache->put('probe', 1); }")
                source_class(root, "src/Features/Alpha/Actions/CacheUnlisted.php",
                             r"public function run(\Illuminate\Contracts\Cache\Repository $cache): void { $cache->put('probe', 1); }")
                source_class(root, "src/Features/Alpha/Actions/CacheWrongKind.php",
                             r"public function run(\Illuminate\Contracts\Cache\Repository $cache): void { $cache->put('probe', 1); }")
                source_class(root, "src/Features/Alpha/Actions/UnknownTable.php",
                             r"public function run(\Illuminate\Database\ConnectionInterface $db): void { $db->table('undeclared')->delete(); }")
                manifest(root, "Alpha", {
                    "table:alpha": [writer("Alpha", name) for name in (
                        "Write", "ForeignWrite", "DynamicWrite", "CacheWrongKind", "UnknownTable",
                    )],
                    "store:alpha": [writer("Alpha", "CacheWrite")],
                })
                self.analyse(root, rule, {
                    ("src/Features/Alpha/Actions/ForeignWrite.php", "packageArchitecture.foreignWrite"),
                    ("src/Features/Alpha/Actions/Unlisted.php", "packageArchitecture.writeOwner"),
                    ("src/EntryPoints/Write.php", "packageArchitecture.writeLocation"),
                    ("src/Features/Alpha/Actions/DynamicUnlisted.php", "packageArchitecture.writeOwner"),
                    ("src/Features/Alpha/Actions/CacheUnlisted.php", "packageArchitecture.writeOwner"),
                    ("src/Features/Alpha/Actions/CacheWrongKind.php", "packageArchitecture.writeOwner"),
                    ("src/Features/Alpha/Actions/UnknownTable.php", "packageArchitecture.writeOwner"),
                })

            with self.subTest(rule=rule.relative_to(ROOT), layout="single"), tempfile.TemporaryDirectory(prefix="dune-single-write-") as tmp:
                root = pathlib.Path(tmp)
                (root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
                write(root, "tools/architecture.json", json.dumps({**CONFIG, "layout": "single"}))
                database = r"public function run(\Illuminate\Database\Query\Builder $query): void { $query->delete(); }"
                cache = r"public function run(\Illuminate\Contracts\Cache\Repository $cache): void { $cache->put('probe', 1); }"
                for directory in ("Actions", "Persistence", "Drivers", "EntryPoints", "Services", "Models"):
                    source_class(root, f"src/{directory}/DatabaseWrite.php", database)
                    source_class(root, f"src/{directory}/CacheWrite.php", cache)
                source_class(root, "src/Queries/Read.php",
                             r"public function run(\Illuminate\Database\Query\Builder $query): void { $query->get(); }")
                source_class(root, "src/EntryPoints/NullsafeWrite.php",
                             r"public function run(?\Illuminate\Database\Query\Builder $query): void { $query?->delete(); }")
                source_class(root, "src/EntryPoints/StaticWrite.php",
                             r"public function run(): void { \Illuminate\Support\Facades\Cache::put('probe', 1); }")
                adapter_policy_packages = {"filament-events", "filament-jnt"}
                adapter_policy = any(item.parents[2].name in adapter_policy_packages for item in rules)
                forbidden_directories = ("EntryPoints", "Services", "Models")
                if adapter_policy:
                    forbidden_directories += ("Actions", "Persistence", "Drivers")
                self.analyse(root, rule, {
                    (f"src/{directory}/{operation}.php", "packageArchitecture.writeLocation")
                    for directory in forbidden_directories
                    for operation in ("DatabaseWrite", "CacheWrite")
                } | {
                    ("src/EntryPoints/NullsafeWrite.php", "packageArchitecture.writeLocation"),
                    ("src/EntryPoints/StaticWrite.php", "packageArchitecture.writeLocation"),
                })


if __name__ == "__main__":
    unittest.main()
