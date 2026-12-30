#!/usr/bin/env node
// What an arm answered next to what a real database server answered, check by
// check.
//
//   node compare-native.mjs --arm-results results/b0 --native-results results/native-mysql --out results/native-mysql \
//        [--arm-round <file> --native-round <file>] [--table results/native-mysql.json]
//
// Reads core-workflows.json and mapping-workflows.json of both directories,
// their module-breadth.json when both have one (the modules that the native
// run reached, stage by stage) and, when given, one result of perf-round.mjs
// for each (the flows and the totals they read; no time). Writes
// comparison.json and comparison.md, and with --table one flat list: check,
// the value of each run, equal or not. Only what each run observed is
// compared; the "ok" of a check is the script's own expectation and is shown
// beside it, not used. Times, dates, page sizes, the address of the site and the
// random names of stored files are left out.
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { isDeepStrictEqual } from "node:util";

const given = {};
for (let i = 2; i < process.argv.length; i += 2) given[process.argv[i].replace(/^--/u, "")] = process.argv[i + 1];
for (const name of ["arm-results", "native-results", "out"]) if (!given[name]) throw new Error(`--${name} is required`);
const read = (directory, file) => JSON.parse(readFileSync(join(directory, file), "utf8"));

// Fields that differ between any two runs, whatever the database.
const VOLATILE = /(?:^|_)(?:ms|reload_ms|elapsed_ms)$|^o:(?:created|modified)$|^bytes$/u;
function plain(value) {
  if (Array.isArray(value)) return value.map(plain);
  if (value && typeof value === "object") {
    return Object.fromEntries(Object.entries(value).filter(([key]) => !VOLATILE.test(key)).map(([key, inner]) => [key, plain(inner)]));
  }
  if (typeof value !== "string") return value;
  return value
    .replace(/https?:\/\/127\.0\.0\.1:\d+(?:\/playground\/[^/]+\/[^/]+)?/gu, "<site>")
    .replace(/\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\+00:00)?/gu, "<time>")
    .replace(/key_identity=[^&\s"]+&key_credential=[^&\s"]+/gu, "key_identity=…&key_credential=…")
    // The random name that Omeka gives a stored file.
    .replace(/\b[0-9a-f]{40}\b/gu, "<file>");
}
const short = (value, length = 420) => {
  const text = JSON.stringify(value);
  return text === undefined ? "" : text.length > length ? `${text.slice(0, length)}…` : text;
};

const sets = [];
const core = { arm: read(given["arm-results"], "core-workflows.json"), native: read(given["native-results"], "core-workflows.json") };
sets.push({ name: "core workflows", arm: core.arm.checks, native: core.native.checks });
const spatial = { arm: read(given["arm-results"], "mapping-workflows.json"), native: read(given["native-results"], "mapping-workflows.json") };
for (const module of Object.keys(spatial.native.results)) {
  sets.push({ name: module, arm: spatial.arm.results[module]?.checks ?? [], native: spatial.native.results[module].checks });
}

// The module run: what each stage of a module gave, for the modules that the native run reached.
const tidy = (sql) => String(sql).replace(/\s+/gu, " ").trim();
const stagesOf = (run) =>
  run.modules
    .filter((row) => row.stages && row.failed_sql && row.classification !== "skipped")
    .flatMap((row) => [
      { id: `${row.module} ${row.version}: classification`, description: "the rule of module-breadth.mjs", observed: { classification: row.classification, reason: row.reason } },
      ...run.stage_order.map((stage) => {
        const failed = row.failed_sql.filter((one) => one.stage === stage);
        return {
          id: `${row.module} ${row.version}: ${stage}`,
          description: `stage ${stage} of module-breadth.mjs`,
          ok: row.stages[stage] === "ok",
          failed_sql: failed,
          observed: {
            result: row.stages[stage],
            failed_statements: failed.map((one) => ({ sql: tidy(one.sql), error: one.error ? `${one.error.code}: ${one.error.message}` : (one.replayed?.message ?? one.replayed ?? null) })),
            ...(stage === "operate" ? { answered: row.exercised, not_answered: [...row.hard_failures, ...row.soft_failures].map((one) => `${one.kind}: ${one.what}`), specific: row.specific?.observed ?? null } : {}),
          },
        };
      }),
    ]);
const breadth = ["arm-results", "native-results"].map((name) => (existsSync(join(given[name], "module-breadth.json")) ? read(given[name], "module-breadth.json") : null));
if (breadth[0] && breadth[1]) sets.push({ name: "module stages", arm: stagesOf(breadth[0]), native: stagesOf(breadth[1]) });

// One round of perf-round.mjs for each: whether each flow passed and the totals it read.
const flowsOf = (file) => {
  const round = JSON.parse(readFileSync(file, "utf8"));
  return round.flows.map((flow) => ({
    id: `performance round: ${flow.name}`,
    description: "a flow of perf-round.mjs; a flow passes when every total it reads is the expected one",
    ok: flow.ok,
    observed: { passed: flow.ok, error: flow.error ?? null, totals_read: (round.detail.flows[flow.name]?.totals ?? []).map((one) => one.read), failed_statements: round.detail.flows[flow.name]?.failedStatements ?? null },
  }));
};
if (given["arm-round"] && given["native-round"]) sets.push({ name: "performance round flows", arm: flowsOf(given["arm-round"]), native: flowsOf(given["native-round"]) });

// Every statement that failed in the arm, and whether it failed in the same checks of the native run.
const failedIn = (checks) => {
  const found = new Map();
  for (const check of checks) {
    for (const one of check.failed_sql ?? []) {
      const entry = found.get(tidy(one.sql)) ?? { checks: [], error: null };
      if (!entry.checks.includes(check.id)) entry.checks.push(check.id);
      entry.error ??= one.error ? `${one.error.code}: ${one.error.message}` : null;
      found.set(tidy(one.sql), entry);
    }
  }
  return found;
};
const statements = { arm: [], native: [] };
for (const set of [...sets]) {
  const native = failedIn(set.native);
  for (const [sql, entry] of failedIn(set.arm)) {
    const id = `${set.name}: ${sql}`;
    const also = native.get(sql);
    statements.arm.push({ id, description: sql, observed: { failed: true, error: entry.error ?? "in the row of the check", checks: entry.checks } });
    statements.native.push({ id, description: sql, observed: also ? { failed: true, error: also.error ?? "in the row of the check", checks: also.checks } : { failed: false, note: "no statement failed like this one in the same set; what it answered is in the rows of those checks" } });
  }
}
sets.push({ name: "statements that failed in the arm", arm: statements.arm, native: statements.native });

const comparison = {
  arm: core.arm.arm,
  arm_library: core.arm.library?.installed_sha256 ?? null,
  native: core.native.arm,
  native_server: core.native.library?.server_version ?? null,
  native_driver: core.native.library?.driver ?? null,
  omeka: core.native.library?.omeka ?? null,
  sets: [],
};
for (const set of sets) {
  const armById = new Map(set.arm.map((check) => [check.id, check]));
  const rows = set.native.map((native) => {
    const arm = armById.get(native.id);
    const observed = { arm: arm ? plain(arm.observed) : undefined, native: plain(native.observed) };
    return {
      id: native.id,
      request: native.request ?? native.description ?? null,
      same: Boolean(arm) && isDeepStrictEqual(observed.arm, observed.native),
      arm: observed.arm,
      native: observed.native,
      // The scripts' own expectation, for reference.
      script_ok: { arm: arm?.ok ?? arm?.matches_expectation ?? null, native: native.ok ?? native.matches_expectation ?? null },
      // Core workflows only: true or false against the computed expectation, null where a check has none.
      ...(set.name === "core workflows" ? { matches_expectation: { arm: arm?.matches_expectation ?? null, native: native.matches_expectation ?? null } } : {}),
      failed_sql: { arm: arm?.failed_sql?.length ?? 0, native: native.failed_sql?.length ?? 0 },
    };
  });
  comparison.sets.push({ name: set.name, checks: rows.length, same: rows.filter((row) => row.same).length, differ: rows.filter((row) => !row.same).map((row) => row.id), rows });
}
writeFileSync(join(given.out, "comparison.json"), `${JSON.stringify(comparison, null, 2)}\n`);
if (given.table) {
  // The same rows as one flat list, the two values under the names of the runs.
  const table = {
    omeka: comparison.omeka,
    [comparison.arm]: `Playground arm, bridge ${comparison.arm_library}`,
    [comparison.native]: `${comparison.native_driver} on MySQL ${comparison.native_server}`,
    note: "equal: what the two runs observed is the same, apart from times, dates, page sizes, the address of the site and the random names of stored files. matches_computed_expectation (core workflows): true or false for each run, null where the check has no computed expectation.",
    sets: comparison.sets.map((set) => ({ set: set.name, checks: set.checks, equal: set.same })),
    rows: comparison.sets.flatMap((set) =>
      set.rows.map((row) => ({ set: set.name, check: row.id, [comparison.arm]: row.arm ?? null, [comparison.native]: row.native, equal: row.same, ...(row.matches_expectation ? { matches_computed_expectation: { [comparison.arm]: row.matches_expectation.arm, [comparison.native]: row.matches_expectation.native } } : {}) })),
    ),
  };
  writeFileSync(given.table, `${JSON.stringify(table, null, 2)}\n`);
}

const lines = [
  `# ${comparison.arm} next to MySQL ${comparison.native_server}`,
  "",
  `Omeka S ${comparison.omeka}. Arm \`${comparison.arm}\`: bridge ${comparison.arm_library}. Native: \`${comparison.native_driver}\` on MySQL ${comparison.native_server}.`,
  "The same scripts sent the same requests to both. A row is \"same\" when what the two runs observed is equal, apart from times, dates, page sizes, the address of the site and the random names of stored files.",
  "",
  "| Set | Checks | Same | Differ |",
  "| --- | ---: | ---: | ---: |",
  ...comparison.sets.map((set) => `| ${set.name} | ${set.checks} | ${set.same} | ${set.differ.length} |`),
];
for (const set of comparison.sets) {
  lines.push("", `## ${set.name}: the ${set.differ.length} checks that differ`, "");
  for (const row of set.rows.filter((one) => !one.same)) {
    lines.push(`### ${row.id}`, "", row.request ? `\`${String(row.request).replace(/`/gu, "'")}\`` : "", "", `- ${comparison.arm}: \`${short(row.arm).replace(/`/gu, "'")}\``, `- MySQL: \`${short(row.native).replace(/`/gu, "'")}\``, "");
  }
}
writeFileSync(join(given.out, "comparison.md"), `${lines.join("\n")}\n`);
console.log(comparison.sets.map((set) => `${set.name}: ${set.same} of ${set.checks} the same`).join("; "));
