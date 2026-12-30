// The answers of several runs of sql-cases.json side by side, as Markdown:
//
//   node sql-cases-table.mjs <label>=<result json> [<label>=<result json> ...]
//
// The first run is the one under test; a row is marked when another run answers differently.
import { readFileSync } from "node:fs";

const runs = process.argv.slice(2).map((argument) => {
  const [label, file] = argument.split("=");
  return { label, ...JSON.parse(readFileSync(file, "utf8")) };
});
if (runs.length < 2) throw new Error("usage: sql-cases-table.mjs <label>=<result json> <label>=<result json> ...");
const show = (answer) => {
  if (answer && typeof answer === "object" && !Array.isArray(answer) && "error" in answer && !("multi" in answer)) return `error ${answer.error}: ${answer.message}`;
  if (typeof answer === "number") return `${answer} row(s)`;
  return JSON.stringify(answer);
};
const cell = (text) => String(text).replace(/\|/gu, "\\|").replace(/\n/gu, " ");
for (const [index, entry] of runs[0].cases.entries()) {
  console.log(`### ${entry.id}\n`);
  console.log(`| | statement | ${runs.map((run) => `${run.label} (${run.on.split(" ")[0]})`).join(" | ")} |`);
  console.log(`|---|---|${runs.map(() => "---").join("|")}|`);
  for (const [position, { statement }] of entry.answers.entries()) {
    const answers = runs.map((run) => show(run.cases[index].answers[position].answer));
    // Two servers word the same error differently: compare the number, not the text.
    const key = (text) => (/^error (\d+)/u.exec(text)?.[0] ?? text.replace(/"message(?:_after_the_rest)?":"(?:[^"\\]|\\.)*"/gu, ""));
    const differs = answers.slice(1).some((answer) => key(answer) !== key(answers[0]));
    const text = cell(typeof statement === "string" ? statement : `multi_query: ${statement.multi}`);
    const fence = text.includes("`") ? "``" : "`";
    console.log(`| ${differs ? "**≠**" : ""} | ${fence} ${text} ${fence} | ${answers.map(cell).join(" | ")} |`);
  }
  console.log("");
}
