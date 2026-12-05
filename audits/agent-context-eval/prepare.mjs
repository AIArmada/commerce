import { execFileSync } from "node:child_process";
import { mkdtempSync, mkdirSync, readFileSync, realpathSync, rmSync, writeFileSync } from "node:fs";
import { dirname, isAbsolute, join, relative, resolve, sep } from "node:path";
import { tmpdir } from "node:os";
import { fileURLToPath } from "node:url";
import { verifyFrozenInputs } from "./frozen-inputs.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const [freezePath, outputPath] = process.argv.slice(2);
if (process.argv.length !== 4) throw new Error("usage: node prepare.mjs private-freeze.json isolated-workspace-root");
const frozen = JSON.parse(readFileSync(freezePath, "utf8"));
const base = resolve(outputPath);
const coordinator = realpathSync(dirname(resolve(freezePath)));
verifyFrozenInputs(coordinator, frozen);
const within = (child, parent) => { const r = relative(parent, child); return r === "" || (!r.startsWith(".." + sep) && r !== ".." && !isAbsolute(r)); };
if (within(base, coordinator) || within(coordinator, base) || within(base, realpathSync(root)) || within(realpathSync(root), base)) throw new Error("Keep workspace, source repository and coordinator separate.");
if (!Array.isArray(frozen.allocation) || frozen.allocation.length !== 9) throw new Error("Expected nine frozen assignments.");
mkdirSync(base, { recursive: true, mode: 0o700 });
const actualBase = realpathSync(base);
if (within(actualBase, coordinator) || within(coordinator, actualBase) || within(actualBase, realpathSync(root)) || within(realpathSync(root), actualBase)) throw new Error("Workspace resolves to an unsafe path.");
const cleanEnv = Object.fromEntries(Object.entries(process.env).filter(([key]) => !key.startsWith("GIT_")));
cleanEnv.GIT_CONFIG_NOSYSTEM = "1";
cleanEnv.GIT_CONFIG_GLOBAL = "/dev/null";
const git = (directory, args, env = cleanEnv) => execFileSync("git", ["-C", directory, ...args], { env, encoding: "utf8", maxBuffer: 32 * 1024 * 1024 });
const metadata = [];
const seen = new Set();
const seenAssignments = new Set();
for (const assignment of frozen.allocation) {
    if (!/^[0-9a-f]{32}$/.test(assignment.id) || seen.has(assignment.id) || !["A", "B", "C"].includes(assignment.condition) || ![1, 2, 3].includes(assignment.replicate)) throw new Error("Invalid assignment.");
    const key = assignment.condition + ":" + assignment.replicate;
    if (seenAssignments.has(key)) throw new Error("Duplicate assignment.");
    seen.add(assignment.id);
    seenAssignments.add(key);
    const commit = frozen.snapshots[assignment.condition];
    const expectedTree = frozen.snapshot_trees[assignment.condition];
    if (!/^[0-9a-f]{40}$/.test(commit) || !/^[0-9a-f]{40}$/.test(expectedTree) || git(root, ["rev-parse", commit + "^{tree}"]).trim() !== expectedTree) throw new Error("Frozen tree mismatch.");
    const work = join(actualBase, assignment.id);
    mkdirSync(work, { mode: 0o700 });
    const scratch = mkdtempSync(join(tmpdir(), "commerce-ablation-index-"));
    try {
        const indexEnv = { ...cleanEnv, GIT_INDEX_FILE: join(scratch, "index") };
        git(root, ["read-tree", commit], indexEnv);
        git(root, ["checkout-index", "--all", "--prefix=" + work + "/"], indexEnv);
    } finally {
        rmSync(scratch, { recursive: true, force: true });
    }
    git(work, ["init", "--initial-branch=work", "--template="]);
    git(work, ["-c", "core.autocrlf=false", "add", "--force", "--all"]);
    const actualTree = git(work, ["write-tree"]).trim();
    if (actualTree !== expectedTree) throw new Error("Materialized worktree differs from frozen input: " + assignment.id);
    const commitEnv = { ...cleanEnv, GIT_AUTHOR_NAME: "Benchmark", GIT_AUTHOR_EMAIL: "benchmark@example.test", GIT_COMMITTER_NAME: "Benchmark", GIT_COMMITTER_EMAIL: "benchmark@example.test", GIT_AUTHOR_DATE: "2000-01-01T00:00:00Z", GIT_COMMITTER_DATE: "2000-01-01T00:00:00Z" };
    git(work, ["-c", "commit.gpgsign=false", "commit", "--no-verify", "-m", "Benchmark input"], commitEnv);
    const initial = git(work, ["rev-parse", "HEAD"]).trim();
    if (git(work, ["status", "--porcelain"]).trim() !== "" || git(work, ["remote"]).trim() !== "") throw new Error("Trial workspace is not clean or has a remote.");
    metadata.push({ id: assignment.id, initial_commit: initial, workspace: work });
}
writeFileSync(join(coordinator, "workspaces.json"), JSON.stringify(metadata, null, 2) + "\n", { flag: "wx", mode: 0o600 });
console.log("Prepared nine independent clean repositories without source history or remotes. Mount only one workspace per worker; isolation and provider execution are separate prerequisites.");
