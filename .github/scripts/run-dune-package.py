import json
import pathlib
import shlex
import subprocess
import sys
import importlib.util

spec = importlib.util.spec_from_file_location("dune_coverage", pathlib.Path(__file__).with_name("check-dune-coverage.py"))
coverage = importlib.util.module_from_spec(spec)
spec.loader.exec_module(coverage)


def run_command(package, name, cwd, args):
    prefix = f"[{package.name} {name}]"
    try:
        result = subprocess.run(
            args,
            cwd=cwd,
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
    manifest = json.loads((package / "composer.json").read_text())
    errors = coverage.coverage_errors(package, manifest)
    if errors:
        print("\n".join(errors), file=sys.stderr, flush=True)
        return 1
    invocations, _ = coverage.architecture_invocations(package, manifest["scripts"])
    failed = False
    for name, (cwd, args) in invocations.items():
        if run_command(package, name, cwd, args):
            failed = True
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
