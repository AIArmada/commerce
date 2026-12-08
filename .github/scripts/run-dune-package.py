import json
import pathlib
import shlex
import subprocess
import sys


def run_command(package, name, args):
    prefix = f"[{package.name} {name}]"
    try:
        result = subprocess.run(
            args,
            cwd=package,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            errors="replace",
            check=False,
        )
    except OSError as error:
        print(f"{prefix} could not execute {shlex.join(args)}: {error}", file=sys.stderr, flush=True)
        return 1

    if result.returncode:
        lines = [f"{prefix} FAILED ({result.returncode}): {shlex.join(args)}"]
        lines.extend(f"{prefix} {line}" for line in result.stdout.splitlines())
        # Emit the entire buffered command output together, rather than mixing
        # individual lines from parallel package processes.
        print("\n".join(lines), file=sys.stderr, flush=True)
    else:
        print(f"{prefix} passed: {shlex.join(args)}", flush=True)
    return result.returncode


def main():
    package = pathlib.Path(sys.argv[1])
    if package.name == "commerce-support":
        root = package.resolve().parents[1]
        return run_command(package, "arch:writes", [
            "php", str(root / "vendor/bin/phpstan"), "analyse",
            "-c", str(root / "tools/dune-cutover/commerce-support.neon"),
            "--autoload-file", str(root / "tools/dune-cutover/CommerceSupportOwnershipRule.php"),
            "--no-progress",
        ])
    scripts = json.loads((package / "composer.json").read_text()).get("scripts", {})
    failed = False
    for name in ("arch:writes",):
        if name not in scripts:
            continue
        commands = scripts[name] if isinstance(scripts[name], list) else [scripts[name]]
        parsed = [shlex.split(command) for command in commands]
        if all(args and args[0] == "@php" and not any(
            arg in ("&&", "||", "|", ";", ">", "<") for arg in args
        ) for args in parsed):
            invocations = [["php", *args[1:]] for args in parsed]
        else:
            # Execute complex Composer definitions once, without repeating
            # any earlier direct commands from the same script.
            invocations = [["composer", name]]
        for args in invocations:
            if run_command(package, name, args):
                failed = True
                break
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
