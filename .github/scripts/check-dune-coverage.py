import datetime
import json
import pathlib
import re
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


def unique_json_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError(f"duplicate architecture JSON key {key}")
        result[key] = value
    return result


def exception_errors(package, exceptions):
    prefix = f"{package.name}: "
    if not isinstance(exceptions, list):
        return [prefix + "architecture exceptions must be a list"]
    fields = {"rule", "file", "target", "reason", "owner", "expires"}
    errors = []
    seen = set()
    today = datetime.datetime.now(datetime.timezone.utc).date()
    for index, exception in enumerate(exceptions):
        label = prefix + f"architecture exception {index + 1}: "
        if not isinstance(exception, dict) or set(exception) != fields or any(
            not isinstance(value, str) or not value.strip() for value in exception.values()
        ):
            errors.append(label + "requires exactly rule, file, target, reason, owner and expires")
            continue
        if exception["rule"] not in ("feature-private", "driver-direct"):
            errors.append(label + "unsupported exception rule")
        if any(char in exception["file"] + exception["target"] for char in "*?"):
            errors.append(label + "file and target must be exact, not wildcard patterns")
        try:
            expiry = datetime.date.fromisoformat(exception["expires"])
            if expiry.isoformat() != exception["expires"] or expiry < today:
                raise ValueError("noncanonical or expired date")
        except ValueError:
            errors.append(label + "expires must be a current or future YYYY-MM-DD date")
        identity = (exception["rule"], exception["file"], exception["target"])
        if identity in seen:
            errors.append(label + "duplicate exception identity")
        seen.add(identity)
    return errors


def architecture_config_errors(package, manifest):
    path = package / "tools/architecture.json"
    if not path.is_file():
        return []
    try:
        config = json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_json_object)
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
    if not isinstance(namespace, str) or not namespace or not isinstance(psr4, dict) or psr4.get(namespace + "\\") not in ("src", "src/"):
        errors.append(f"{package.name}: architecture namespace must match Composer src PSR-4 mapping")
    if config.get("layout") == "single" and any((package / "src/Features").glob("*/feature.json")):
        errors.append(f"{package.name}: feature manifests require modular architecture enforcement")
    anti_slop = config.get("antiSlop")
    for key in REQUIRED_ANTI_SLOP:
        if not isinstance(anti_slop, dict) or anti_slop.get(key) is not True:
            errors.append(f"{package.name}: architecture antiSlop.{key} must be true")
    errors.extend(exception_errors(package, config.get("exceptions")))
    return errors


def write_config_errors(package, source):
    prefix = f"{package.name}: "
    lines = [line.rstrip() for line in source.splitlines() if line.strip() and not line.lstrip().startswith("#")]
    blocks = {}
    current = None
    for line in lines:
        if re.fullmatch(r"[A-Za-z]+:", line):
            current = line[:-1]
            if current in blocks:
                return [prefix + f"duplicate write config block {current}"]
            blocks[current] = []
        elif current is None or not line.startswith("    ") or "\t" in line:
            return [prefix + "noncanonical write config structure"]
        else:
            blocks[current].append(line)
    if not {"parameters", "services"} <= blocks.keys() or blocks.keys() - {"parameters", "services", "expandRelativePaths"}:
        return [prefix + "write config requires parameters and services without external includes"]
    parameters = {}
    current = None
    for line in blocks["parameters"]:
        match = re.fullmatch(r"    ([A-Za-z]+):(?: (.*))?", line)
        if match:
            current, value = match.groups()
            if current in parameters:
                return [prefix + f"duplicate write config parameter {current}"]
            parameters[current] = [value or ""]
        elif current is None or not line.startswith("        "):
            return [prefix + "noncanonical write config parameter structure"]
        else:
            parameters[current].append(line)
    allowed = {
        "customRulesetUsed": [["true"]],
        "paths": [["", "        - ../src"], ["", "        - ../src", "        - ../config"]],
        "configDirectories": [
            ["", "        - ../config"],
            ["", "        - %currentWorkingDirectory%/config"],
            ["", "        - %currentWorkingDirectory%/config", f"        - %currentWorkingDirectory%/packages/{package.name}/config"],
        ],
        "excludePaths": [["", "        analyse:", "            - ../database/migrations/*", "            - ../src/Features/*/Database/Migrations/*"]],
        "tmpDir": [[f"../../../build/phpstan-arch-{package.name}"]],
        "reportUnmatchedIgnoredErrors": [["false"]],
        "ignoreErrors": [["", "        - identifier: 'larastan.noEnvCallsOutsideOfConfig'"]],
    }
    errors = []
    for key in ("customRulesetUsed", "paths", "tmpDir"):
        if key not in parameters:
            errors.append(prefix + f"missing write config parameter {key}")
    for key, value in parameters.items():
        if key not in allowed or value not in allowed[key]:
            errors.append(prefix + f"unsupported or unsafe write config parameter {key}")
    if "ignoreErrors" in parameters and parameters.get("reportUnmatchedIgnoredErrors") != ["false"]:
        errors.append(prefix + "architecture-only Larastan ignore requires explicit unmatched handling")
    if "expandRelativePaths" in blocks and blocks["expandRelativePaths"] != ["    - '[parameters][configDirectories][]'"]:
        errors.append(prefix + "unsafe write config relative path expansion")
    service = [
        "    -",
        r"        class: PackageArchitecture\StaticAnalysis\PackageOwnedWriteRule",
    ]
    tags = ["        tags:", "            - phpstan.rules.rule"]
    allowed_services = [service + tags] + [
        service + ["        arguments:", f"            projectRoot: {value}"] + tags
        for value in ("null", "%currentWorkingDirectory%", f"%currentWorkingDirectory%/packages/{package.name}")
    ]
    if blocks["services"] not in allowed_services:
        errors.append(prefix + "write config must register the owning-write rule with its canonical tag and root")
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
    write_config = package / "tools/package-phpstan.neon"
    if write_config.is_file():
        errors.extend(write_config_errors(package, write_config.read_text(encoding="utf-8")))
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
