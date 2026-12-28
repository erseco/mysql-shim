// This fragment runs in the application's existing mysql-shim.spec.mjs.
test("measure application requests with verified driver", async ({ page, baseURL, browser }, info) => {
  const name = PLAYGROUND_NAME;
  const moodle = name === "moodle";
  const omeka = name === "omeka-s";
  const accelerated = EXPECTED_NATIVE;
  const sample = { browser: browser.version(), starts_ms: [], linear_bytes: [], phases_ms: {}, fetches: [],
    console_errors: 0, page_errors: 0, sandbox_blocks: 0 };
  page.on("pageerror", () => { sample.page_errors++; });
  page.on("console", (event) => {
    if (event.type() === "error") {
      sample.console_errors++;
      // Omeka's intentionally sandboxed PHP info iframe rejects script injection
      // on both backends. Count these separately without granting script execution.
      if (omeka && /^Blocked script execution in 'about:(?:blank|srcdoc)' because the document's frame is sandboxed and the 'allow-scripts' permission is not set\.$/u.test(event.text())) {
        sample.sandbox_blocks++;
      }
    }
    const [label, first, second, third] = event.text().split(" ");
    if (label === "bridge-phase") (sample.phases_ms[first] ??= []).push(Number(second));
    if (label === "bridge-fetch") sample.fetches.push({ type: first, ms: Number(second), bytes: Number(third) });
    if (label === "bridge-start") {
      sample.starts_ms.push(Number(first));
      sample.linear_bytes.push(Number(second));
    }
    if (label === "bridge-end") sample.linear_bytes.push(Number(first));
  });
  const start = performance.now();
  if (moodle) await boot(page, "db=mysql&");
  else if (omeka) await bootWithProbe(page, baseURL);
  else await boot(page, baseURL);
  sample.boot_ms = performance.now() - start;

  const verify = async () => {
    const query = moodle ? { sql: JSON.stringify([ENROLLED]) }
      : omeka ? ["SELECT COUNT(*) FROM mysql_shim_probe"] : "library";
    const { library, answers } = await probe(page, query);
    expect(answers).toEqual(moodle ? [[[STUDENTS.length]]] : omeka ? [[[3]]] : STEPS.library.map(([, answer]) => answer));
    expect(library.source.sha256).toBe(library.sha256);
    expect(library.statements).toBeGreaterThan(0);
    const diagnostics = library.diagnostics;
    expect(diagnostics.php).toMatch(/^8\.3\./u);
    if (accelerated) {
      expect(diagnostics.native.extension).toBe("mysql_sqlite_bridge");
      expect(diagnostics.native.php_version).toBe(diagnostics.php);
      expect(diagnostics.native.sqlite_callbacks).toBe(true);
      for (const key of ["connections", "scans", "classifications"]) {
        expect(diagnostics.native[key]).toBeGreaterThan(0);
      }
    } else {
      expect(diagnostics.native).toBeNull();
    }
    return diagnostics;
  };

  sample.initial = await verify();
  const remoteHost = page.frame({ url: /remote\.html/u });
  const [path, marker] = moodle ? ["/my/", "page-my-index"]
    : omeka ? ["/admin", 'id="dashboard"'] : ["/ListCliente", "formListCliente"];
  sample.requests_ms = await remoteHost.evaluate(async ({ path, marker }) => {
    const site = new URL(document.querySelector("#remote-frame").src);
    const root = site.pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1];
    const elapsed = [];
    for (let i = 0; i < 4; ++i) {
      const start = performance.now();
      const response = await fetch(root + path + "?bridge_sample=1", { cache: "no-store" });
      const html = await response.text();
      elapsed.push(performance.now() - start);
      if (!response.ok || !html.includes(marker)) throw new Error("Missing application page " + path);
    }
    return elapsed;
  }, { path, marker });
  sample.warm = (await verify()).warm;
  expect(sample.warm).toHaveLength(4);
  for (const counters of sample.warm) {
    expect(counters.peak_php_bytes).toBeGreaterThan(0);
    for (const key of ["connections", "scans", "classifications"]) {
      if (accelerated) expect(counters[key]).toBeGreaterThan(0);
      else expect(counters[key]).toBe(0);
    }
  }

  if (moodle) {
    // Reloading during core/ajax cancels the dashboard's pending requests.
    const dashboard = getMoodleFrame(page).locator("body#page-my-index");
    await expect.poll(() => dashboard.evaluate(() =>
      document.readyState === "complete" && globalThis.M?.util?.pending_js?.length === 0)).toBe(true);
  }
  await storeNow(page);
  const before = performance.now();
  await page.reload({ waitUntil: "commit" });
  if (moodle) await waitForPlaygroundReady(page);
  else if (omeka) {
    await waitForRuntimeReady(page);
    await expect(remoteFrame(page).locator("body")).toContainText("MySQL Shim Probe");
  } else await waitForCustomers(page);
  sample.reload_ms = performance.now() - before;
  sample.reopened = await verify();
  expect(sample.starts_ms.length).toBeGreaterThan(0);
  for (const phase of ["extract", "login", moodle ? "snapshot" : "install"]) {
    expect(sample.phases_ms[phase]?.[0]).toBeGreaterThanOrEqual(0);
  }
  expect(sample.linear_bytes.every(bytes => Number.isFinite(bytes) && bytes > 0)).toBe(true);
  info.annotations.push({ type: "bridge", description: JSON.stringify(sample) });
  expect(sample.page_errors).toBe(0);
  expect(sample.console_errors).toBe(sample.sandbox_blocks);
});
