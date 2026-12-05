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

DIRECT_WRITE = [
    "@php", "../../vendor/bin/phpstan", "analyse", "-c",
    "tools/package-phpstan.neon",
    "--autoload-file=tools/Architecture/PackageOwnedWriteRule.php",
    "--no-progress",
]
REQUIRED_ANTI_SLOP = (
    "banAppImports",
    "banHostGlobalMutations",
    "banSleep",
    "banEnvOutsideConfig",
    "banModelUnguard",
    "banInlineSuppressions",
    "commentHygiene",
)
BOUNDARY = ["@php", "tools/package-check.php"]
WRAPPER = ["@php", "tools/arch-writes.php"]

def root_write_command(package):
    tools = f"packages/{package.name}/tools"
    return [
        "cd", "../..", "&&", "php", "vendor/bin/phpstan", "analyse", "-c",
        f"{tools}/package-phpstan.neon",
        f"--autoload-file={tools}/Architecture/PackageOwnedWriteRule.php",
        "--no-progress",
    ]


def architecture_invocations(package, scripts):
    errors = []
    invocations = {}
    for name in ARCH_SCRIPTS:
        commands = scripts.get(name)
        commands = [commands] if isinstance(commands, str) else commands
        if not isinstance(commands, list) or len(commands) != 1 or not isinstance(commands[0], str):
            errors.append(f"{package.name}: expected one canonical invocation for {name}")
            continue
        try:
            args = shlex.split(commands[0])
        except ValueError as error:
            errors.append(f"{package.name}: invalid invocation in {name}: {error}")
            continue
        cwd = package
        command = ["php", *args[1:]]
        if name == "arch:boundaries":
            allowed = args == BOUNDARY
        elif args == root_write_command(package):
            allowed = True
            cwd = package.parent.parent
            command = args[3:]
        elif args == WRAPPER:
            allowed = (package / "tools/arch-writes.php").is_file()
        else:
            allowed = args in (DIRECT_WRITE, DIRECT_WRITE + ["--debug"])
        if not allowed:
            errors.append(f"{package.name}: noncanonical or missing checker invocation for {name}")
            continue
        invocations[name] = (cwd, command)
    if scripts.get("arch:check") != ["@arch:boundaries", "@arch:writes"]:
        errors.append(f"{package.name}: arch:check must invoke boundaries and writes in order")
    return invocations, errors


def architecture_config_errors(package, manifest):
    path = package / "tools/architecture.json"
    if not path.is_file():
        return []
    try:
        config = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        return [f"{package.name}: invalid architecture config: {error}"]
    if not isinstance(config, dict):
        return [f"{package.name}: expected architecture config object"]
    errors = []
    if type(config.get("schema")) is not int or config["schema"] != 1 or config.get("kind") != "package":
        errors.append(f"{package.name}: invalid package architecture schema")
    if config.get("sourceDir") != "src" or config.get("layout") not in ("single", "modular"):
        errors.append(f"{package.name}: architecture must scan canonical src with a valid layout")
    namespace = config.get("namespace")
    autoload = manifest.get("autoload", {})
    psr4 = autoload.get("psr-4", {}) if isinstance(autoload, dict) else {}
    if not isinstance(namespace, str) or not namespace or not isinstance(psr4, dict) or psr4.get(namespace + "\\") != "src/":
        errors.append(f"{package.name}: architecture namespace must match Composer src PSR-4 mapping")
    if config.get("layout") == "single" and any((package / "src/Features").glob("*/feature.json")):
        errors.append(f"{package.name}: feature manifests require modular architecture enforcement")
    anti_slop = config.get("antiSlop")
    for key in REQUIRED_ANTI_SLOP:
        if not isinstance(anti_slop, dict) or anti_slop.get(key) is not True:
            errors.append(f"{package.name}: architecture antiSlop.{key} must be true")
    if not isinstance(config.get("exceptions"), list):
        errors.append(f"{package.name}: architecture exceptions must be a list")
    return errors


def coverage_errors(package, manifest):
    errors = []
    scripts = manifest.get("scripts", {})
    if not isinstance(scripts, dict):
        return [f"{package.name}: invalid Composer scripts"]
    if package.name == "csuite":
        if manifest.get("type") != "metapackage":
            errors.append("csuite: expected Composer metapackage")
        if any(name in scripts for name in (*ARCH_SCRIPTS, "arch:check")):
            errors.append("csuite: metapackage must not declare runtime architecture scripts")
        return errors
    _, invocation_errors = architecture_invocations(package, scripts)
    errors.extend(invocation_errors)
    for path in REQUIRED_FILES:
        if not (package / path).is_file():
            errors.append(f"{package.name}: missing {path}")
    errors.extend(architecture_config_errors(package, manifest))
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
