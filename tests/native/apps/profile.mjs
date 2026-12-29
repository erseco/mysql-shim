// Optional application profiling in a separate, disposable distribution.
// The release benchmark never calls this path.
import { execFileSync } from "node:child_process";
import { readFileSync, writeFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { replace } from "./stage.mjs";

export function profile(copy, instrument) {
  const output = copy + "-instrumented";
  execFileSync("php", [resolve(instrument), copy, output], { stdio: "inherit" });
  const path = join(output, "src/Engine.php");
  const source = readFileSync(path, "utf8");
  const entry = "public function query(string $sql): Result\n    {";
  const code = [
    entry,
    "        $before = Profile::$accounted;",
    "        $start = hrtime(true);",
    "        try {",
    "            return $this->profiledQuery($sql);",
    "        } finally {",
    "            Profile::end('engineOther', $start, $before);",
    "        }",
    "    }",
    "",
    "    private function profiledQuery(string $sql): Result",
    "    {",
  ].join("\n");
  writeFileSync(path, replace(source, entry, code));
  execFileSync("php", ["-l", path], { stdio: "inherit" });
  return output;
}
