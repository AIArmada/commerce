import json
import pathlib
import shlex
import sys

ARCH_SCRIPTS = ("arch:boundaries", "arch:writes")
REQUIRED_FILES = (
    "tools/architecture.json",
    "tools/package-check.php",
    "tools/package-phpstan.neon",
    "tools/Architecture/PackageOwnedWriteRule.php",
)


def coverage_errors(package, manifest):
    errors = []
    scripts = manifest.get("scripts", {})
    if not isinstance(scripts, dict):
        return [f"{package.name}: invalid Composer scripts"]
    if package.name == "csuite":
        if manifest.get("type") != "metapackage":
            errors.append("csuite: expected Composer metapackage")
        if any(name in scripts for name in ARCH_SCRIPTS):
            errors.append("csuite: metapackage must not declare runtime architecture scripts")
        return errors
    for name in ARCH_SCRIPTS:
        commands = scripts.get(name)
        commands = [commands] if isinstance(commands, str) else commands
        if not isinstance(commands, list) or not commands or any(
            not isinstance(command, str) or not command.strip() for command in commands
        ):
            errors.append(f"{package.name}: missing or empty Composer script {name}")
            continue
        try:
            if any(not shlex.split(command) for command in commands):
                errors.append(f"{package.name}: empty invocation in {name}")
        except ValueError as error:
            errors.append(f"{package.name}: invalid invocation in {name}: {error}")
    for path in REQUIRED_FILES:
        if not (package / path).is_file():
            errors.append(f"{package.name}: missing {path}")
    return errors


def main():
    root = pathlib.Path(__file__).resolve().parents[2]
    manifests = sorted(root.glob("packages/*/composer.json"))
    if not manifests:
        raise RuntimeError("No Composer package manifests found")
    errors = []
    for path in manifests:
        errors.extend(coverage_errors(path.parent, json.loads(path.read_text(encoding="utf-8"))))
    for error in errors:
        print(error, file=sys.stderr)
    print(f"Checked architecture coverage of {len(manifests)} Composer packages")
    return int(bool(errors))


if __name__ == "__main__":
    sys.exit(main())
