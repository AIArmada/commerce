import pathlib
import re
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


class CommandTests(unittest.TestCase):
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
    print(f"Checked {len(paths)} first-party skill entrypoints and {len(root_guidance)} root guidance files")
    return int(failed)


if __name__ == "__main__":
    suite = unittest.defaultTestLoader.loadTestsFromTestCase(CommandTests)
    if not unittest.TextTestRunner().run(suite).wasSuccessful():
        sys.exit(1)
    sys.exit(main())
