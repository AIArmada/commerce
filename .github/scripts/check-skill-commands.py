import json
import pathlib
import re
import shlex
import sys
import unittest

COMMAND = re.compile(r"\bphpstan(?:\.phar)?\s+(?:analyse|analyze)\b", re.I)
PROSE_LEVEL = re.compile(r"\bPHPStan\s+level\s+\d+\b", re.I)
LEVEL = re.compile(r"(?:^|\s)(?:--level(?:[=\s]+)|-l(?:[=\s]*))(?:\d+|max)(?=\s|$|[\x60;])", re.I)


def violations(source):
    result = []
    logical = ""
    start = 1
    for number, line in enumerate(source.splitlines(), 1):
        if not logical:
            start = number
        if line.rstrip().endswith("\\"):
            logical += line.rstrip()[:-1] + " "
            continue
        logical += line
        match = COMMAND.search(logical)
        if match and LEVEL.search(logical[match.end():]):
            result.append(start)
        logical = ""
    return result


def prose_violations(source):
    return [number for number, line in enumerate(source.splitlines(), 1) if PROSE_LEVEL.search(line)]


REQUIREMENT = re.compile(r"^\s*(?:[-*]\s*|\|\s*)(Laravel|PostgreSQL)\s*(?:\|\s*)?\^?(\d+)\b", re.I)


def installation_requirement_violations(source, expected):
    result = []
    for number, line in enumerate(source.splitlines(), 1):
        match = REQUIREMENT.match(line)
        if match and int(match.group(2)) != expected[match.group(1).lower()]:
            result.append(number)
    return result


def installation_baseline(root):
    composer = json.loads((root / "composer.json").read_text(encoding="utf-8"))
    laravel = re.fullmatch(r"\^(\d+)(?:\.\d+)*", composer["require-dev"]["laravel/framework"])
    postgres = set(re.findall(r"^\s*image:\s*postgres:(\d+)(?:[-\w.]*)\s*$", (root / ".github/workflows/ci.yml").read_text(encoding="utf-8"), re.M))
    if laravel is None or len(postgres) != 1:
        raise RuntimeError("Cannot resolve a single Laravel and PostgreSQL major baseline")
    return {"laravel": int(laravel.group(1)), "postgresql": int(postgres.pop())}



def phpstan_policy_violations(source, command):
    errors = []
    sections = {}
    current = None
    saw_parameters = False
    for number, line in enumerate(source.splitlines(), 1):
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        if not saw_parameters:
            if line != "parameters:":
                errors.append(f"line {number}: expected canonical parameters block; external includes are not allowed")
                break
            saw_parameters = True
            continue
        match = re.fullmatch(r"    ([A-Za-z][A-Za-z0-9]*):(?:[ ]*(.*))?", line)
        if match:
            name, value = match.groups()
            if name in sections:
                errors.append(f"line {number}: duplicate PHPStan parameter {name}")
            current = name
            sections[name] = [value or ""]
        elif current is not None and line.startswith("        ") and "\t" not in line:
            sections[current].append(line.strip())
        else:
            errors.append(f"line {number}: unsupported PHPStan configuration structure")
    if sections.get("paths") != ["", "- packages", "- stubs/phpstan/trait_usage_harness.php"]:
        errors.append("root PHPStan must analyse all packages and the trait usage harness")
    if sections.get("excludePaths") != [
        "", "analyseAndScan:", "- vendor", "- 'packages/*/vendor/*'",
        "- '*/Testing/*'", "- 'packages/*/resources/data/*'",
        "- 'packages/*/resources/boost/*/assets/*'",
    ]:
        errors.append("root PHPStan exclusions must match the canonical non-production paths")
    if sections.get("level") != ["8"]:
        errors.append("root PHPStan level must be 8")
    if sections.get("reportUnmatchedIgnoredErrors") != ["true"]:
        errors.append("PHPStan must report unmatched ignored errors")
    ignores = sections.get("ignoreErrors", [])
    if len(ignores) != 2 or ignores[0] != "" or not re.fullmatch(
        r"""- identifier: (?:'missingType\.generics'|"missingType\.generics"|missingType\.generics)""",
        ignores[1],
    ):
        errors.append("root PHPStan ignoreErrors must contain only identifier missingType.generics")
    if any(key in sections for key in ("customRulesetUsed", "ignoreErrors!", "checkMissingIterableValueType")):
        errors.append("root PHPStan must use its standard level-based ruleset")
    try:
        args = shlex.split(command) if isinstance(command, str) else []
    except ValueError:
        args = []
    if args[:2] != ["phpstan", "analyse"] or any(
        not re.fullmatch(r"--memory-limit=\d+[KMG]?|--no-progress", arg)
        for arg in args[2:]
    ):
        errors.append("Composer test:phpstan must run root analysis without level, config or path overrides")
    return errors


class CommandTests(unittest.TestCase):
    def test_root_phpstan_policy(self):
        source = """parameters:
    paths:
        - packages
        - stubs/phpstan/trait_usage_harness.php
    excludePaths:
        analyseAndScan:
            - vendor
            - 'packages/*/vendor/*'
            - '*/Testing/*'
            - 'packages/*/resources/data/*'
            - 'packages/*/resources/boost/*/assets/*'
    level: 8
    reportUnmatchedIgnoredErrors: true
    ignoreErrors:
        - identifier: 'missingType.generics'
"""
        command = "phpstan analyse --memory-limit=2G"
        self.assertEqual(phpstan_policy_violations(source, command), [])
        for changed in (
            source.replace("level: 8", "level: 6"),
            source.replace("- packages\n", "- packages/cart\n"),
            source.replace("        - stubs/phpstan/trait_usage_harness.php\n", ""),
            source.replace("- vendor", "- packages"),
            source.replace("            - vendor\n", "            - vendor\n            - 'packages/*/src/*'\n"),
            source.replace("level: 8", "level: 8\n    level: 0"),
            source.replace("reportUnmatchedIgnoredErrors: true", "reportUnmatchedIgnoredErrors: false"),
            source.replace("missingType.generics", "argument.type"),
            source + "        - identifier: argument.type\n",
            source + "          path: packages/cart\n",
            "includes:\n    - baseline.neon\n" + source,
            source + "    customRulesetUsed: true\n",
            source.replace("    level: 8", "    'level': 8"),
            source.replace("    ignoreErrors:", "    ignoreErrors: []"),
        ):
            with self.subTest(source=changed):
                self.assertTrue(phpstan_policy_violations(changed, command))
        for changed in (
            command + " --level=6",
            command + " -c other.neon",
            command + " packages/cart/src",
            command + " --generate-baseline",
            ["phpstan analyse", "echo done"],
            "echo skipped",
        ):
            with self.subTest(command=changed):
                self.assertTrue(phpstan_policy_violations(source, changed))

    def test_reject_overrides(self):
        for command in (
            "vendor/bin/phpstan analyse --level=6",
            "php vendor/bin/phpstan analyze --level 8",
            "phpstan analyse -l6",
            "phpstan analyse -l max",
            "phpstan analyse \\\n --level=6",
            "Run `phpstan analyse --level=6`",
        ):
            self.assertEqual(violations(command), [1], command)

    def test_reject_duplicated_prose_level(self):
        self.assertEqual(prose_violations("Use PHPStan level 6."), [1])
        self.assertEqual(prose_violations("Use the configured PHPStan level."), [])

    def test_installation_requirements(self):
        expected = {"laravel": 13, "postgresql": 19}
        self.assertEqual(installation_requirement_violations("- Laravel 10+\n| PostgreSQL | 13+ |", expected), [1, 2])
        self.assertEqual(installation_requirement_violations("- Laravel ^13.0\n| PostgreSQL | 19+ |\nPostgreSQL 18 upgrade", expected), [])
        self.assertEqual(installation_requirement_violations("- Laravel application\n- PostgreSQL (required)", expected), [])

    def test_allow_configured_level(self):
        for command in (
            "vendor/bin/phpstan analyse --no-progress",
            "phpstan analyse -c tools/package-phpstan.neon",
            "Use the configured PHPStan level.",
            "pest --level=6",
        ):
            self.assertEqual(violations(command), [], command)


def main():
    root = pathlib.Path(__file__).resolve().parents[2]
    paths = sorted({*root.glob("packages/*/resources/boost/skills/*/SKILL.md"), *root.glob(".ai/skills/*/SKILL.md"), *root.glob(".github/copilot/skills/commerce-*/SKILL.md")})
    if not paths:
        raise RuntimeError("No first-party skills found")
    failed = False
    root_manifest = json.loads((root / "composer.json").read_text(encoding="utf-8"))
    for error in phpstan_policy_violations(
        (root / "phpstan.neon").read_text(encoding="utf-8"),
        root_manifest.get("scripts", {}).get("test:phpstan"),
    ):
        print(f"PHPStan policy: {error}", file=sys.stderr)
        failed = True
    for path in paths:
        for line in violations(path.read_text(encoding="utf-8")):
            print(f"{path.relative_to(root)}:{line}: use the configured PHPStan level; remove the command-line override", file=sys.stderr)
            failed = True
    root_guidance = [
        root / "AGENTS.md",
        root / "CONTRIBUTING.md",
        root / ".github/pull_request_template.md",
        *root.glob(".ai/guidelines/*.blade.php"),
        *root.glob(".ai/rules/*.md"),
    ]
    for path in root_guidance:
        source = path.read_text(encoding="utf-8")
        for line in sorted(set(violations(source) + prose_violations(source))):
            print(f"{path.relative_to(root)}:{line}: use repository PHPStan configuration, not a duplicated numeric level", file=sys.stderr)
            failed = True
    installation_docs = sorted(root.glob("packages/*/docs/02-installation.md"))
    if not installation_docs:
        raise RuntimeError("No package installation documents found")
    baseline = installation_baseline(root)
    troubleshooting_docs = sorted(root.glob("packages/*/docs/99-troubleshooting.md"))
    if not troubleshooting_docs:
        raise RuntimeError("No package troubleshooting documents found")
    readmes = sorted(root.glob("packages/*/README.md"))
    if not readmes:
        raise RuntimeError("No package README files found")
    package_docs = sorted(root.glob("packages/*/docs/**/*.md"))
    if not package_docs:
        raise RuntimeError("No package documentation found")
    for path in sorted(set(package_docs + readmes)):
        source = path.read_text(encoding="utf-8")
        for line in sorted(set(violations(source) + prose_violations(source))):
            print(f"{path.relative_to(root)}:{line}: use repository PHPStan configuration, not a duplicated numeric level", file=sys.stderr)
            failed = True
        if path not in installation_docs and path not in readmes:
            continue
        for line in installation_requirement_violations(source, baseline):
            print(f"{path.relative_to(root)}:{line}: installation requirement differs from repository baseline {baseline}", file=sys.stderr)
            failed = True
    print(f"Checked {len(paths)} first-party skill entrypoints, {len(root_guidance)} root guidance files and {len(package_docs)} package documents and {len(readmes)} package READMEs")
    return int(failed)


if __name__ == "__main__":
    suite = unittest.defaultTestLoader.loadTestsFromTestCase(CommandTests)
    if not unittest.TextTestRunner().run(suite).wasSuccessful():
        sys.exit(1)
    sys.exit(main())
