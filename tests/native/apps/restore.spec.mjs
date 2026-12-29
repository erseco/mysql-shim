import { readFileSync } from "node:fs";
import { expect, test } from "@playwright/test";
import { packProbeModule, remoteFrame, waitForRuntimeReady, storeNow, repoPath, open } from "./helpers/probe.mjs";

test.beforeAll(({ browserName: _ }, info) => packProbeModule(info));
test("EasyAdmin gzip backup restores into a fresh PHP-WASM database", async ({ page, baseURL, browser }) => {
  const { admin } = JSON.parse(readFileSync(repoPath("playground.config.json")));
  const errors = [];
  page.on("pageerror", e => errors.push(e.name));
  await page.context().route("**/*", route => new URL(route.request().url()).origin === baseURL
    ? route.continue() : route.abort());
  const blueprint = {
    settings: { version_notifications: "0" },
    modules: ["Common", "EasyAdmin"].map(name => ({ name, source: new URL("dist/local-inputs/" + name + ".zip", baseURL).href })),
    "x-playground": { landingPage: "/admin" },
  };
  blueprint.modules.push({ name: "MysqlShimProbe", source: new URL(
    "dist/e2e/MysqlShimProbe-" + test.info().project.name + "-" + test.info().workerIndex + ".zip", baseURL).href });
  const remote = remoteFrame(page);
  const dashboard = async () => {
    await waitForRuntimeReady(page);
    await expect(remote.locator("#dashboard")).toBeVisible();
  };
  const recover = async phase => {
    const result = await page.frame({ url: /remote\.html/u }).evaluate(async recovery => {
      const current = new URL(document.querySelector("#remote-frame").src);
      const root = current.pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1];
      const response = await fetch(root + "/modules/MysqlShimProbe/probe.php", {
        method: "POST", cache: "no-store", body: new URLSearchParams({ recovery }),
      });
      if (!response.ok) throw new Error("PHP probe HTTP status " + response.status);
      const data = await response.json().catch(() => null);
      return data?.answers?.[0] ?? { invalid: true };
    }, phase);
    expect(result.phase).toBe(phase);
    expect(result).toMatchObject({ php: "8.3.37", sqlite: "3.51.0", tables: 32, compared: 29, rows: 416, foreignKeyColumns: 49 });
    if (phase === "backup") {
      expect(result.pulls).toBe(2);
      expect(result.statements).toBe(111);
    }
    return result;
  };
  const login = async () => {
    await open(page, "/login");
    await remote.locator("#email").fill(admin.email);
    await remote.locator("#password").fill(admin.password);
    await remote.locator('[name="submit"]').click();
    await expect(remote.locator("#dashboard")).toBeVisible();
    await recover("verify");
    await open(page, "/admin/item");
    await expect(remote.locator(".resource-name")).toHaveText(["Árbol España Κρήτη العربية"]);
  };
  const payload = Buffer.from(JSON.stringify(blueprint)).toString("base64url");
  await page.goto("/?blueprint=" + payload);
  await dashboard();
  const { phase: _, ...result } = await recover("backup");
  await login();
  await storeNow(page);
  await page.reload({ waitUntil: "commit" });
  await dashboard();
  await recover("select-copy");
  await login();
  expect(errors).toEqual([]);
  test.info().annotations.push({ type: "recovery", description: JSON.stringify({
    version: browser.version(), ...result, logins: 2, reload: true,
  }) });
});
