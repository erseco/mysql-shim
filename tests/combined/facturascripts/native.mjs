// The control of the Playground: the same FacturaScripts core on a real server (PHP-FPM and
// MySQL, in the containers of native.sh). FS_NATIVE=<name of the application's container>
// makes lib.mjs drive that server with the same steps.
//
// A new site is set up with the Playground's own code, taken from the host checkout: its
// blueprint rules, its wizard script and its installer of plugins and seed data. That code
// asks its PHP runtime to write files and to run them; here the files are written into the
// container with `docker exec` and run over HTTP, as the Playground runs them.
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { pathToFileURL } from "node:url";

export const NATIVE = process.env.FS_NATIVE ?? "";
const ROOT = "/var/www/html";
const PLAYGROUND_ROOT = "/www/facturascripts";
const MARK = "/persist/mutable/config/blueprint-state.json";

const quote = (path) => `'${path.replaceAll("'", "'\\''")}'`;
const inside = (command, input) => execFileSync("docker", ["exec", "-i", "-u", "root", NATIVE, "sh", "-c", command], { input, maxBuffer: 256 * 1024 * 1024 });

// What the Playground's installer asks of its PHP runtime.
function runtime(base) {
  return {
    analyzePath: async (path) => {
      try {
        inside(`test -e ${quote(path)}`);
        return { exists: true };
      } catch {
        return { exists: false };
      }
    },
    mkdir: async (path) => { inside(`mkdir -p ${quote(path)} && chmod 755 ${quote(path)}`); },
    unlink: async (path) => { inside(`rm -f ${quote(path)}`); },
    writeFile: async (path, bytes) => { inside(`mkdir -p "$(dirname ${quote(path)})" && cat > ${quote(path)} && chmod 644 ${quote(path)}`, Buffer.from(bytes)); },
    readFile: async (path) => new Uint8Array(inside(`cat ${quote(path)}`)),
    request: async (request) => {
      const url = new URL(request.url);
      return fetch(new URL(url.pathname.replace(ROOT, "") + url.search, base));
    },
  };
}

// Set a new server up as the Playground sets a new site up: the first request, the wizard,
// the plugins and the seed of the blueprint, every table. Gives what each step answered.
export async function setUp(host, base, rawBlueprint) {
  const php = runtime(base);
  if ((await php.analyzePath(MARK)).exists) throw new Error("This server was set up before: every run needs a new one (native.sh down, native.sh up)");
  // The host's modules read the address of the page when they load.
  globalThis.location ??= new URL(base);
  const load = (file) => import(pathToFileURL(join(host, file)).href);
  const { normalizeBlueprint, buildEffectivePlaygroundConfig } = await load("src/shared/blueprint.js");
  const { buildWizardScript } = await load("src/runtime/wizard-script.js");
  const { materializeBlueprintAddons } = await load("src/runtime/addons.js");
  const raw = JSON.parse(readFileSync(join(host, "playground.config.json"), "utf8"));
  // The Playground fetches a plugin through the proxy of its server. Here the ZIP is read
  // from the same directory of the host checkout, without a proxy.
  delete raw.addonProxyPath;
  delete raw.addonProxyUrl;
  const blueprint = normalizeBlueprint(rawBlueprint, raw);
  const config = buildEffectivePlaygroundConfig(raw, blueprint);
  const run = async (name, source) => {
    await php.writeFile(`${ROOT}/${name}`, new TextEncoder().encode(source.replaceAll(PLAYGROUND_ROOT, ROOT)));
    try {
      const response = await fetch(`${base}/${name}`);
      return { status: response.status, text: await response.text() };
    } finally {
      await php.unlink(`${ROOT}/${name}`);
    }
  };
  const done = {};

  const first = await fetch(`${base}/`);
  done.firstRequest = first.status;
  if (first.status >= 500) throw new Error(`The first request answered ${first.status}: ${(await first.text()).slice(0, 300)}`);

  const wizard = await run("_playground_wizard.php", buildWizardScript(config));
  try {
    done.wizard = JSON.parse(wizard.text);
  } catch {
    throw new Error(`The wizard script answered ${wizard.status}: ${wizard.text.slice(0, 500)}`);
  }
  if (!done.wizard.ok) throw new Error(`The wizard script failed: ${wizard.text.slice(0, 500)}`);

  // FS_NATIVE_TABLES_FIRST=1 is the order of an installation on a server: every table of the
  // core exists before a plugin is enabled. The Playground enables the plugins of a blueprint
  // first, and MySQL then refuses the tables that a plugin gives a foreign key to one of its
  // own tables, which is not there yet.
  if (process.env.FS_NATIVE_TABLES_FIRST === "1") done.modelsBeforeThePlugins = (await everyModel()).text.slice(0, 200);

  const fromServer = globalThis.fetch;
  const origin = new URL(base).origin;
  globalThis.fetch = async (url, options) => {
    const asked = new URL(String(url));
    if (asked.origin === origin && asked.pathname.startsWith("/dist/local-inputs/")) return new Response(readFileSync(join(host, decodeURIComponent(asked.pathname))));
    return fromServer(url, options);
  };
  const said = [];
  try {
    done.blueprint = await materializeBlueprintAddons({ php, blueprint, fsRoot: ROOT, publish: (text) => said.push(text), config, manifestVersion: "native" });
  } catch (error) {
    throw new Error(`Plugin blueprint execution failed: ${String(error.message ?? error).slice(0, 1500)}`);
  } finally {
    globalThis.fetch = fromServer;
  }

  // The same loop as the Playground's last step ("Verifying all database tables").
  function everyModel() {
    return run("_playground_init_models.php", `<?php
require_once '${ROOT}/config.php';
require_once '${ROOT}/vendor/autoload.php';
use FacturaScripts\\Core\\Tools;
header('Content-Type: application/json');
$loaded = 0;
foreach (Tools::folderScan(Tools::folder('Dinamic', 'Model')) as $fileName) {
    if ('.php' !== substr($fileName, -4)) { continue; }
    $className = 'FacturaScripts\\\\Dinamic\\\\Model\\\\' . substr($fileName, 0, -4);
    try { new $className(); $loaded++; } catch (\\Throwable $e) {}
}
echo json_encode(['ok' => true, 'models' => $loaded]);
`);
  }
  done.models = (await everyModel()).text.slice(0, 200);
  done.install = config.install;
  return done;
}

// The Playground signs its visitor in by itself. Here the login page does it.
export async function signIn(page, user = "admin", password = "admin") {
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const nick = page.locator('form:has(input[name="action"][value="login"]) input[name="fsNick"]');
  if (!(await nick.count())) return;
  await nick.fill(user);
  await page.locator('form:has(input[name="action"][value="login"]) input[name="fsPassword"]').fill(password);
  await Promise.all([
    page.waitForResponse((response) => response.request().method() === "POST", { timeout: 60_000 }),
    page.locator('form:has(input[name="action"][value="login"]) button[type="submit"]').click(),
  ]);
  await page.waitForLoadState("domcontentloaded");
  if (await page.locator('input[name="fsNick"]').count()) throw new Error(`The login page did not let ${user} in`);
}

// Which server answers: versions of PHP and MySQL, and what the core says of itself.
export function versions() {
  const php = inside("php84 -r 'echo PHP_VERSION;'").toString();
  const core = inside(`php84 -r 'require "${ROOT}/vendor/autoload.php"; echo FacturaScripts\\Core\\Kernel::version();'`).toString();
  return { php, core };
}
