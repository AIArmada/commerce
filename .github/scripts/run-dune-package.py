import json
import pathlib
import shlex
import subprocess
import sys

package = pathlib.Path(sys.argv[1])
scripts = json.loads((package / "composer.json").read_text()).get("scripts", {})
for name in ("arch:boundaries", "arch:writes"):
    if name not in scripts:
        continue
    commands = scripts[name] if isinstance(scripts[name], list) else [scripts[name]]
    for command in commands:
        args = shlex.split(command)
        if args and args[0] == "@php" and not any(arg in ("&&", "||", "|", ";", ">", "<") for arg in args):
            subprocess.run(["php", *args[1:]], cwd=package, check=True)
        else:
            # Preserve Composer-specific script semantics for nontrivial definitions.
            subprocess.run(["composer", name], cwd=package, check=True)
            break
