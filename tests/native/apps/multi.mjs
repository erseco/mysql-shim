// Use the original MultiCompany demo and its pinned plugin. Only the module
// download and extra test probe are local.
STEPS.multi = [
  ["SELECT COUNT(*) FROM empresas", []],
  ["SELECT COUNT(*) FROM facturascli", []],
  ["SELECT COUNT(*) FROM facturasprov", []],
];
test("MultiCompany demo switches companies and reopens its data", async ({ page, baseURL }) => {
  const demo = JSON.parse(readFileSync(repoPath("dist/local-inputs/MultiCompany.json"), "utf8"));
  expect(demo.plugins).toEqual(["https://github.com/erseco/facturascripts-plugin-MultiCompany/archive/b425429470399967bd7e87e97f5320581d043ab4.zip"]);
  demo.plugins = [new URL("/dist/local-inputs/MultiCompany.zip", baseURL).href, new URL(zipPath(test.info()), baseURL).href];
  const payload = Buffer.from(JSON.stringify(demo)).toString("base64url");
  await page.goto("/?blueprint=" + payload);
  const cards = remote(page).locator("button.mc-company-card");
  await expect(cards.first()).toBeVisible();
  expect(await cards.count()).toBeGreaterThanOrEqual(2);
  const initial = await probe(page, "multi");
  const counts = initial.answers.map(rows => Number(rows[0][0]));
  expect(counts[0]).toBeGreaterThanOrEqual(2);
  expect(counts[1]).toBeGreaterThan(0);
  expect(counts[2]).toBeGreaterThan(0);
  await cards.first().click();
  await expect(cards.first()).not.toBeVisible();
  await open(page, "/ListFacturaCliente");
  await expect(remote(page).locator("#formListFacturaCliente tr.clickableListRow").first()).toBeVisible();
  await open(page, "/SelectCompany");
  await cards.nth(1).click();
  await expect(cards.first()).not.toBeVisible();
  await open(page, "/ListFacturaCliente");
  await expect(remote(page).locator("#formListFacturaCliente tr.clickableListRow").first()).toBeVisible();
  await storeNow(page);
  await page.reload({ waitUntil: "commit" });
  await expect(page.locator("#address-input")).toBeEnabled();
  await expect(remote(page).locator("body")).not.toBeEmpty();
  expect((await probe(page, "multi")).answers).toEqual(initial.answers);
});
