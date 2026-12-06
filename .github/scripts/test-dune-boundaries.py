import datetime
import hashlib
import json
import pathlib
import subprocess
import tempfile
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[2]
CHECKERS = sorted(ROOT.glob("packages/*/tools/package-check.php"))
CONFIG = {
    "schema": 1,
    "kind": "package",
    "layout": "single",
    "namespace": "DuneProbe",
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


class BoundaryCheckerTests(unittest.TestCase):
    def invoke(self, checker, root, code):
        result = subprocess.run(
            ["php", str(checker), "--root=" + str(root), "--json"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=20,
        )
        self.assertEqual(result.returncode, code, result.stdout + result.stderr)
        if code == 2:
            return result.stderr
        self.assertEqual(result.stderr, "")
        data = json.loads(result.stdout)
        self.assertEqual(data["namespace"], CONFIG["namespace"])
        self.assertEqual(data["layout"], "single")
        return data["findings"]

    def fixture(self, root):
        if not (root / "vendor").exists():
            (root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        write(root, "tools/architecture.json", json.dumps(CONFIG))
        write(root, "config/probe.php", "<?php return ['key' => env('PROBE_KEY')];\n")
        write(root, "src/Data/Receipt.php", r"""<?php
namespace DuneProbe\Data;
final readonly class Receipt {
    public function __construct(public int $id) {}
}
""")
        write(root, "src/Probe.php", """<?php
namespace DuneProbe;
final class Probe {
    public function read(): string {
        return 'sleep() env() @phpstan-ignore';
    }
}
""")

    def test_real_parser_contract_for_every_distinct_checker(self):
        self.assertTrue(CHECKERS, "No package boundary checkers found")
        groups = {}
        for checker in CHECKERS:
            groups.setdefault(hashlib.sha256(checker.read_bytes()).hexdigest(), []).append(checker)
        for checkers in groups.values():
            checker = checkers[0]
            print(f"Boundary probe: {checker.relative_to(ROOT)} ({len(checkers)} identical package copies)", flush=True)
            with self.subTest(checker=checker.relative_to(ROOT)), tempfile.TemporaryDirectory(prefix="dune-boundary-") as tmp:
                root = pathlib.Path(tmp)
                self.fixture(root)
                self.assertEqual(self.invoke(checker, root, 0), [])
                write(root, "src/Probe.php", r"""<?php
namespace DuneProbe;
use App\Models\User;
use Illuminate\Database\Eloquent\Model as OrmModel;
use Illuminate\Support\Sleep as Delay;
use Illuminate\Support\Facades\DB;
final class Probe {
    public function mutate(): void {
        \sleep(1);
        \usleep(1);
        \time_nanosleep(0, 1);
        \time_sleep_until(1);
        Delay::sleep(1);
        \env('PROBE_KEY');
        OrmModel::unguard();
        OrmModel::preventLazyLoading();
        DB::prohibitDestructiveCommands();
        // @phpstan-ignore-next-line
        // DO NOT REMOVE
        \dump('debug');
    }
}
""")
                write(root, "src/Data/Receipt.php", r"""<?php
namespace DuneProbe\Data;
use Illuminate\Database\Eloquent\Model;
class Receipt {
    public function model(): Model { throw new \LogicException(); }
}
""")
                write(root, "src/Incorrect.php", "<?php namespace DuneProbe; final class Other {}\n")
                findings = self.invoke(checker, root, 1)
                observed = {(row["file"], row["rule"], row["target"]) for row in findings}
                required = {
                    ("src/Probe.php", "package-host-leak", r"App\Models\User"),
                    ("src/Probe.php", "banned-footgun", "sleep()"),
                    ("src/Probe.php", "banned-footgun", "usleep()"),
                    ("src/Probe.php", "banned-footgun", "time_nanosleep()"),
                    ("src/Probe.php", "banned-footgun", "time_sleep_until()"),
                    ("src/Probe.php", "banned-footgun", "Sleep::sleep"),
                    ("src/Probe.php", "banned-footgun", "env()"),
                    ("src/Probe.php", "banned-footgun", r"Illuminate\Database\Eloquent\Model::unguard"),
                    ("src/Probe.php", "host-global-mutation", r"Illuminate\Database\Eloquent\Model::preventLazyLoading"),
                    ("src/Probe.php", "host-global-mutation", "DB::prohibitDestructiveCommands"),
                    ("src/Probe.php", "banned-footgun", "dump()"),
                    ("src/Data/Receipt.php", "contract-shape", r"DuneProbe\Data\Receipt"),
                    ("src/Data/Receipt.php", "contract-leak", r"Illuminate\Database\Eloquent\Model"),
                    ("src/Incorrect.php", "namespace-path", r"DuneProbe\Other"),
                }
                self.assertFalse(required - observed, required - observed)
                for rule in ("no-suppression", "comment-hygiene"):
                    self.assertTrue(any(row["file"] == "src/Probe.php" and row["rule"] == rule for row in findings), rule)
                self.assertFalse(any(row["file"] == "config/probe.php" for row in findings))

                self.fixture(root)
                (root / "src/Incorrect.php").unlink()
                write(root, "src/Probe.php", r"""<?php
namespace DuneProbe;
use DuneProbe\Drivers\Adapter;
final class Probe {
    public function adapter(): Adapter { throw new \LogicException(); }
}
""")
                driver = self.invoke(checker, root, 1)
                self.assertEqual({row["rule"] for row in driver}, {"driver-direct"})
                exception = {
                    "rule": "driver-direct",
                    "file": "src/Probe.php",
                    "target": r"DuneProbe\Drivers\Adapter",
                    "reason": "isolated test fixture",
                    "owner": "probe",
                    "expires": (datetime.datetime.now(datetime.timezone.utc).date() + datetime.timedelta(days=1)).isoformat(),
                }
                write(root, "tools/architecture.json", json.dumps({**CONFIG, "exceptions": [exception]}))
                self.assertEqual(self.invoke(checker, root, 0), [])
                for change, message in (
                    ({"expires": "2000-01-01"}, "Expired"),
                    ({"target": "DuneProbe\\Drivers\\*"}, "exact file/target"),
                    ({"target": "DuneProbe\\Drivers\\Other"}, "Stale unused exception"),
                    ({"rule": "banned-footgun"}, "allowed rule"),
                ):
                    with self.subTest(exception=change):
                        write(root, "tools/architecture.json", json.dumps({**CONFIG, "exceptions": [{**exception, **change}]}))
                        self.assertIn(message, self.invoke(checker, root, 2))


if __name__ == "__main__":
    unittest.main()
