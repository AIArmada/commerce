#!/usr/bin/env bash
set -euo pipefail

# Discover package scripts and preserve their exact arguments.
python3 - <<'PY' | xargs -0 -r -P "$(nproc)" -n 1 python3 .github/scripts/run-dune-package.py
import glob, json, os, pathlib, sys
changed = (os.environ.get("CHANGED_PACKAGES") or "all").strip() or "all"
selected = None if changed == "all" else set(json.loads(changed))
for path in sorted(glob.glob("packages/*/composer.json")):
    package = pathlib.Path(path).parent
    if selected is not None and package.name not in selected:
        continue
    scripts = json.loads(pathlib.Path(path).read_text()).get("scripts", {})
    if package.name == "csuite":
        continue
    for name in ("arch:boundaries", "arch:writes"):
        if not scripts.get(name):
            raise SystemExit(f"{package.name}: missing architecture script {name}")
    vendor = package / "vendor"
    if not vendor.exists() and not vendor.is_symlink():
        vendor.symlink_to("../../vendor", target_is_directory=True)
    sys.stdout.buffer.write(os.fsencode(package) + b"\0")
PY
