
// Append only in disposable FacturaScripts test copies. Keep every original assertion.
import { createHash as saveHash } from "node:crypto";
const saveTraces = new WeakMap();
test.beforeEach(async ({ page }, info) => {
  const name = info.title.startsWith("installs, keeps data") ? "EditFabricante" :
    info.title.startsWith("a full credit note") ? "EditFacturaCliente" : null;
  if (!name) return;
  const trace = { name, submissions: [], navigations: [] };
  saveTraces.set(page, trace);
  await page.addInitScript(() => {
    window.addEventListener("submit", ({ target }) => {
      if (target.querySelector('input[name="nombre"],input[value="new-refund"]')) {
        console.info("save-invalid=" + target.querySelectorAll(":invalid").length);
      }
    }, true);
  });
  page.on("console", message => {
    const match = /^save-invalid=(\d+)$/u.exec(message.text());
    if (match) trace.submissions.push(Number(match[1]));
  });
  page.on("response", response => {
    const request = response.request();
    const url = new URL(response.url());
    if (!request.isNavigationRequest() || !url.pathname.endsWith("/" + name)) return;
    const { refresh, location } = response.headers();
    const entry = { method: request.method(), status: response.status(), worker: response.fromServiceWorker(),
      saved: url.searchParams.get("action") === "save-ok", refresh: !!refresh, location: !!location };
    const relative = refresh?.replace(/^0;\s*/u, "") || location;
    if (relative) {
      const target = new URL(relative, url);
      entry.sameController = target.origin === url.origin && target.pathname === url.pathname;
      entry.saveTarget = target.searchParams.get("action") === "save-ok" && !!target.searchParams.get("code");
    }
    trace.navigations.push(entry);
  });
});

test.afterEach(async ({ page }, info) => {
  const trace = saveTraces.get(page);
  if (!trace) return;
  const data = { ...trace, navigations: trace.navigations.slice(), assertions: info.status };
  try {
    data.blank = !(await remote(page).locator("body").innerText()).trim();
    if (data.name === "EditFabricante") {
      await expectListed(page, true);
      data.listed = true;
      await page.waitForTimeout(2500); // Match the host's debounced persistence check.
      await page.reload({ waitUntil: "commit" });
      await waitForDashboard(page);
      await expectListed(page, true);
      data.reopened = true;
    } else {
      const check = async () => {
        await expectAnswers(page, "credit");
        const { answers: [headers, lines, , ledger] } = await probe(page, "invoice");
        expect(headers).toHaveLength(2);
        expect(headers).toContainEqual(STEPS.invoice[0][1][0]);
        expect(lines).toEqual([...STEPS.invoice[1][1], ...STEPS.credit[1][1]]);
        expect(ledger.sort()).toEqual([...STEPS.invoice[3][1], ...STEPS.credit[2][1]].sort());
        return saveHash("sha256").update(JSON.stringify([headers.sort(), lines, ledger])).digest("hex");
      };
      data.posted = await check();
      await storeNow(page);
      await page.reload({ waitUntil: "commit" });
      await waitForCustomers(page);
      data.reopened = await check();
      expect(data.reopened).toBe(data.posted);
    }
    data.verified = true;
  } finally {
    info.annotations.push({ type: "operation", description: JSON.stringify({ save: data }) });
  }
});
