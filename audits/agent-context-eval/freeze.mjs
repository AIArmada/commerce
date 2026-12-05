import { execFileSync } from "node:child_process";
import { createHash, randomBytes, randomInt } from "node:crypto";
import { mkdirSync, readFileSync, realpathSync, writeFileSync } from "node:fs";
import { dirname, isAbsolute, join, relative, resolve, sep } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "../..");
const hash = bytes => createHash("sha256").update(bytes).digest("hex");
const git = (...args) => execFileSync("git", ["-C", root, ...args], { encoding: "utf8", maxBuffer: 32 * 1024 * 1024 });
const requireValue = (condition, message) => { if (!condition) throw new Error(message); };
const text = path => readFileSync(path);
const within = (child, parent) => { const r = relative(parent, child); return r === "" || (!r.startsWith(".." + sep) && r !== ".." && !isAbsolute(r)); };

function tree(commit) {
    const entries = git("ls-tree", "-rz", "--full-tree", commit).split("\0").filter(Boolean);
    return new Map(entries.map(entry => {
        const tab = entry.indexOf("\t");
        const [mode, type, blob] = entry.slice(0, tab).split(" ");
        return [entry.slice(tab + 1), { mode, type, blob }];
    }));
}

const [settingsPath, judgeModel, outputPath] = process.argv.slice(2);
requireValue(process.argv.length === 5, "usage: node freeze.mjs worker-settings.json pinned-judge-model private-coordinator-directory");
const settingsBytes = text(resolve(settingsPath));
const settings = JSON.parse(settingsBytes);
requireValue(typeof settings.model === "string" && settings.model.trim() !== "" && judgeModel.trim() !== "" && settings.model !== judgeModel, "Pin two distinct worker and judge model IDs.");
for (const key of ["max_steps", "max_input_tokens", "max_output_tokens"]) {
    requireValue(Number.isSafeInteger(settings[key]) && settings[key] > 0, "Missing positive worker budget: " + key);
}
requireValue(typeof settings.runner === "string" && settings.runner.trim() !== "", "Pin the runner and version.");
const protocolBytes = text(join(here, "../agent-context-preregistration.json"));
const protocol = JSON.parse(protocolBytes);
requireValue(protocol.probe_fixture.status === "baseline_verified", "Baseline has not reproduced the preregistered task.");
const inventoryBytes = text(join(here, "../agent-context-inventory.tsv"));
const inventory = inventoryBytes.toString("utf8").trimEnd().split("\n").slice(1).map(line => line.split("\t"));
const preserved = new Set(inventory.filter(row => row[5] === "preserved_non_prose").map(row => row[0]));
const isPreserved = path => path === "demo/public/robots.txt" || /^docs\/agents\/audit\/[^/]+\.(py|json)$/.test(path);
requireValue(inventory.every(row => preserved.has(row[0]) === isPreserved(row[0])), "Unexpected non-prose treatment exclusion");
requireValue(preserved.size === protocol.snapshot_validation.preserved_non_prose_files, "Non-prose preservation count mismatch");
const paths = new Set(inventory.map(row => row[0]).filter(path => !preserved.has(path)));
const snapshots = {};
const trees = {};
for (const condition of ["A", "B", "C"]) {
    const snapshot = protocol.snapshots[condition];
    requireValue(git("rev-parse", snapshot.commit + "^{tree}").trim() === snapshot.tree, "Snapshot tree mismatch: " + condition);
    snapshots[condition] = snapshot.commit;
    trees[condition] = tree(snapshot.commit);
    requireValue(Number(git("cat-file", "-s", snapshot.commit + ":AGENTS.md").trim()) === snapshot.root_bytes, "Root size mismatch: " + condition);
}
for (const [path, , blob] of inventory) {
    requireValue(trees.A.get(path)?.blob === blob, "Original inventory mismatch: " + path);
}
for (const condition of ["B", "C"]) {
    const baseline = trees.A;
    const candidate = trees[condition];
    let removed = 0;
    let changed = 0;
    for (const [path, entry] of baseline) {
        const other = candidate.get(path);
        if (path === "AGENTS.md") {
            requireValue(other && other.mode === entry.mode && other.type === entry.type && other.blob !== entry.blob, "Root instruction delta missing.");
            changed++;
        } else if (paths.has(path)) {
            requireValue(!other, "Unexpected instruction in reduced condition: " + path);
            removed++;
        } else {
            requireValue(other && other.mode === entry.mode && other.type === entry.type && other.blob === entry.blob, "Non-treatment content changed: " + path);
        }
    }
    requireValue([...candidate.keys()].every(path => baseline.has(path)), "Unexpected added entry: " + condition);
    requireValue(removed === protocol.snapshot_validation.removed_text_files_each && changed === 1, "Unexpected treatment delta count.");
    requireValue(baseline.size - removed - changed === protocol.snapshot_validation.unchanged_non_treatment_entries, "Unexpected unchanged entry count.");
}
const judgePrompt = text(join(here, "judge-prompt.txt"));
const probes = text(join(here, "AuthzSuperAdminProbe.php"));
const parser = text(join(here, "read-probes.py"));
const allocation = ["A", "B", "C"].flatMap(condition => [1, 2, 3].map(replicate => ({ id: randomBytes(16).toString("hex"), condition, replicate })));
for (let i = allocation.length - 1; i > 0; i--) {
    const j = randomInt(i + 1);
    [allocation[i], allocation[j]] = [allocation[j], allocation[i]];
}
const output = resolve(outputPath);
requireValue(!within(output, realpathSync(root)), "Keep coordinator evidence outside the repository.");
mkdirSync(output, { recursive: true, mode: 0o700 });
requireValue(!within(realpathSync(output), realpathSync(root)), "Coordinator resolves inside the repository.");
const result = {
    snapshots,
    snapshot_trees: Object.fromEntries(["A", "B", "C"].map(c => [c, protocol.snapshots[c].tree])),
    available_text_paths: { A: [...paths].sort(), B: ["AGENTS.md"], C: ["AGENTS.md"] },
    worker_model: settings.model,
    worker_settings_sha256: hash(settingsBytes),
    judge_model: judgeModel,
    judge_prompt_sha256: hash(judgePrompt),
    probe_sha256: hash(Buffer.concat([probes, Buffer.from("\0"), parser])),
    protocol_sha256: hash(protocolBytes),
    inventory_sha256: hash(inventoryBytes),
    allocation
};
for (const [name, bytes] of [
    ["freeze.json", Buffer.from(JSON.stringify(result, null, 2) + "\n")],
    ["worker-settings.json", settingsBytes],
    ["judge-prompt.txt", judgePrompt],
    ["AuthzSuperAdminProbe.php", probes],
    ["read-probes.py", parser],
    ["protocol.json", protocolBytes],
    ["inventory.tsv", inventoryBytes]
]) {
    writeFileSync(join(output, name), bytes, { flag: "wx", mode: 0o600 });
}
console.log("Frozen nine randomized assignments; coordinator data must not be mounted into worker sandboxes.");
