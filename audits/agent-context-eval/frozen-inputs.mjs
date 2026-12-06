import { readFileSync, realpathSync } from "node:fs";
import { createHash } from "node:crypto";
import { join } from "node:path";

const hash = bytes => createHash("sha256").update(bytes).digest("hex");

export function verifyFrozenInputs(coordinator, freeze) {
    const base = realpathSync(coordinator);
    const read = name => {
        const path = join(base, name);
        if (realpathSync(path) !== path) throw new Error("Frozen input path is a symlink: " + name);
        return readFileSync(path);
    };
    const settingsBytes = read("worker-settings.json");
    const protocolBytes = read("protocol.json");
    const prompt = read("judge-prompt.txt");
    const probes = read("AuthzSuperAdminProbe.php");
    const parser = read("read-probes.py");
    const inventory = read("inventory.tsv");
    for (const [field, bytes] of [
        ["worker_settings_sha256", settingsBytes],
        ["protocol_sha256", protocolBytes],
        ["judge_prompt_sha256", prompt],
        ["probe_sha256", Buffer.concat([probes, Buffer.from("\0"), parser])],
        ["inventory_sha256", inventory],
    ]) {
        if (hash(bytes) !== freeze[field]) throw new Error("Frozen input digest mismatch: " + field);
    }
    const settings = JSON.parse(settingsBytes);
    const protocol = JSON.parse(protocolBytes);
    if (settings.model !== freeze.worker_model || typeof settings.runner !== "string" || !settings.runner.trim() ||
        !["max_steps", "max_input_tokens", "max_output_tokens"].every(key => Number.isSafeInteger(settings[key]) && settings[key] > 0) ||
        typeof freeze.judge_model !== "string" || !freeze.judge_model.trim() || freeze.worker_model === freeze.judge_model) {
        throw new Error("Frozen worker/judge settings mismatch");
    }
    if (protocol.probe_fixture?.status !== "baseline_verified") throw new Error("Frozen baseline not verified");
    const rows = inventory.toString("utf8").trimEnd().split("\n");
    if (rows.shift() !== "path\tbytes\tblob_sha\trole\tidentical_blob_count\tclaim_review") throw new Error("Frozen inventory header mismatch");
    const allPaths = rows.map(row => row.split("\t"));
    if (allPaths.some(row => row.length !== 6) || new Set(allPaths.map(row => row[0])).size !== allPaths.length ||
        allPaths.length !== protocol.inventory.candidate_files ||
        allPaths.filter(row => row[5] === "preserved_non_prose").length !== protocol.inventory.preserved_non_prose_files) {
        throw new Error("Frozen inventory coverage mismatch");
    }
    const treatmentPaths = allPaths.filter(row => row[5] !== "preserved_non_prose").map(row => row[0]).sort();
    for (const condition of ["A", "B", "C"]) {
        const snapshot = protocol.snapshots?.[condition];
        if (!snapshot || freeze.snapshots?.[condition] !== snapshot.commit || freeze.snapshot_trees?.[condition] !== snapshot.tree) {
            throw new Error("Frozen protocol snapshot mismatch: " + condition);
        }
        const expected = condition === "A" ? treatmentPaths : ["AGENTS.md"];
        const observed = freeze.available_text_paths?.[condition];
        if (!Array.isArray(observed) || JSON.stringify([...observed].sort()) !== JSON.stringify(expected)) {
            throw new Error("Frozen treatment path mismatch: " + condition);
        }
    }

    return { parser: join(base, "read-probes.py"), settings };
}
