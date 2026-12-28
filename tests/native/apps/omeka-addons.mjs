// Uses the existing Playground fixture and a pinned local copy of each add-on.
// Asset URLs are rewritten before boot. No runtime download is required.
const inputs = BRIDGE_INPUTS;
const addonPath = (file, base) => new URL("/dist/local-inputs/" + file, base).href;

async function startAddonSite(page, baseURL, blueprint) {
  blueprint.settings = { ...blueprint.settings, version_notifications: "0" };
  blueprint.modules.push({
    name: "MysqlShimProbe",
    source: new URL("dist/e2e/MysqlShimProbe-" + test.info().project.name + "-" + test.info().workerIndex + ".zip", baseURL).href,
  });
  const payload = Buffer.from(JSON.stringify(blueprint)).toString("base64url");
  await page.goto("/?blueprint=" + payload);
  await waitForRuntimeReady(page);
  await expect(remoteFrame(page).locator("#dashboard")).toBeVisible();
}

async function addonRequest(page, request) {
  return page.frame({ url: /remote\.html/u }).evaluate(async action => {
    const site = new URL(document.querySelector("#remote-frame").src);
    const root = site.pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1];
    const get = async (path, init = {}) => {
      const response = await fetch(root + path, { cache: "no-store", ...init });
      if (!response.ok) throw new Error("Unexpected Omeka status " + response.status);
      return response;
    };
    if (action === "upload") {
      const html = await (await get("/admin/item/add")).text();
      const token = new DOMParser().parseFromString(html, "text/html").querySelector('input[name$="csrf"]');
      if (!token) throw new Error("Item upload form not found");
      const data = new FormData();
      data.set(token.name, token.value);
      data.set("values_json", "{}");
      data.set("o:media[0][o:ingester]", "upload");
      data.set("o:media[0][file_index]", "0");
      data.set("file[0]", new File(["Disposable text\n"], "probe.txt", { type: "text/plain" }));
      await get("/admin/item/add", { method: "POST", body: data });
      return;
    }
    if (["create", "verify", "export"].includes(action)) {
      const response = await get("/modules/MysqlShimProbe/probe.php", {
        method: "POST", body: new URLSearchParams({ mapping: action }),
      });
      return (await response.json()).answers;
    }
    const items = await (await get("/api/" + action)).json();
    return items.map(x => ({
      title: x["o:title"], source: x["o:source"], label: x["o:label"], prefix: x["o:prefix"],
    }));
  }, request);
}

test("EasyAdmin exports the synthetic item table in PHP", async ({ page, baseURL }) => {
  await startAddonSite(page, baseURL, {
    modules: ["Common", "EasyAdmin"].map(name => ({ name, source: addonPath(name + ".zip", baseURL) })),
    items: [{ title: "Test export" }],
    "x-playground": { landingPage: "/admin" },
  });
  const mode = EXPORT_MODE;
  const expected = { insert: true, finished: true };
  if (mode) Object.assign(expected, {
    rows: 20000, batches: 40,
    firstBatchPulls: mode === "stream" ? 500 : 0,
    pulls: mode === "stream" ? 20001 : 0,
  });
  const answers = await addonRequest(page, "export");
  const { rows, batches, firstBatchPulls, pulls, driver_code } = answers[0];
  test.info().annotations.push({ type: "operation", description: JSON.stringify({
    rows, batches, firstBatchPulls, pulls, driver_code,
  }) });
  expect(answers).toEqual([expected]);
});

test("Omeka provisions add-ons, uploads text and reopens a mapped item", async ({ page, baseURL }) => {
  const local = file => addonPath(file, baseURL);
  const fixture = file => new URL("/tests/e2e/fixtures/blueprints/partials/" + file, baseURL).href;
  const title = "Tenerife España Ελληνικά";
  await startAddonSite(page, baseURL, {
    modules: ["Common", "EasyAdmin", "Mapping"].map(name => ({ name, source: local(name + ".zip") })),
    themes: [{ name: "foundation", source: local("foundation.zip") }],
    vocabularies: [{ $import: fixture("vocabularies.json") }],
    resourceTemplates: [{ $import: fixture("resource-templates.json") }],
    itemSets: [{ title: "Test Collection" }],
    items: [{ title, itemSets: ["Test Collection"], sites: ["demo"] }],
    sites: [{ title: "Demo Site", slug: "demo", theme: "foundation", setAsDefault: true }],
    "x-playground": { landingPage: "/admin" },
  });
  const verify = async () => {
    const modules = await probe(page, [
      "SELECT id FROM module WHERE is_active=1 AND id IN ('Common','EasyAdmin','Mapping') ORDER BY id",
    ]);
    expect(modules.answers).toEqual([[["Common"], ["EasyAdmin"], ["Mapping"]]]);
    expect((await addonRequest(page, "item_sets")).map(x => x.title)).toContain("Test Collection");
    expect((await addonRequest(page, "vocabularies")).map(x => x.prefix)).toContain("pgtest");
    expect((await addonRequest(page, "resource_templates")).map(x => x.label)).toContain("Test Book");
    for (const query of ["fulltext_search=Tenerife", "search=" + encodeURIComponent("Ελληνικά")]) {
      expect((await addonRequest(page, "items?" + query)).map(x => x.title)).toEqual([title]);
    }
    expect((await addonRequest(page, "media")).map(x => x.source)).toContain("probe.txt");
    expect(await addonRequest(page, "verify")).toEqual([[-16.5, 28.5]]);
  };
  await addonRequest(page, "upload");
  expect(await addonRequest(page, "create")).toEqual([[-16.5, 28.5]]);
  await verify();
  await open(page, "/s/demo");
  await expect(remoteFrame(page).locator("body")).toContainText("Demo Site");
  await storeNow(page);
  await page.reload({ waitUntil: "commit" });
  await waitForRuntimeReady(page);
  await verify();
});

for (const name of ["WebMCP", "ThreeDViewer"]) {
  test("ATE blueprint installs " + name + " with its original demo assets", async ({ page, baseURL }) => {
    const mapping = new Map(inputs.map(([file, url]) => [url, addonPath(file, baseURL)]));
    const blueprint = JSON.parse(readFileSync(repoPath("dist/local-inputs/" + name + ".json"), "utf8"));
    expect(blueprint.modules.map(m => m.name)).toEqual([name]);
    blueprint.modules[0].source = addonPath(name + ".zip", baseURL);
    for (const item of blueprint.items) {
      for (const media of item.media) {
        expect(mapping.has(media.url)).toBe(true);
        media.url = mapping.get(media.url);
      }
    }
    await startAddonSite(page, baseURL, blueprint);
    const expected = blueprint.items.map(item => item.title).sort();
    const verify = async () => {
      const module = await probe(page, ["SELECT id FROM module WHERE is_active=1 AND id='" + name + "'"]);
      expect(module.answers).toEqual([[[name]]]);
      expect((await addonRequest(page, "items")).map(x => x.title).sort()).toEqual(expected);
      expect(await addonRequest(page, "media")).toHaveLength(expected.length);
    };
    await verify();
    await storeNow(page);
    await page.reload({ waitUntil: "commit" });
    await waitForRuntimeReady(page);
    await verify();
  });
}
