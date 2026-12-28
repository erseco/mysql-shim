// Append to the sales test immediately after validating the original invoice.
// Submit a complete reversal through EditFacturaCliente's new-refund action.
await open(page, "/EditFacturaCliente?code=1&activetab=refunds");
const refund = remote(page).locator('form:has(input[name="action"][value="new-refund"])');
await expect(refund.locator('select[name="codserie"]')).toHaveValue("R");
const amounts = refund.locator("input.to_refund");
await expect(amounts).toHaveCount(3);
for (let line = 0; line < 3; line++) {
  await amounts.nth(line).fill(["3", "7", "2"][line]);
}
await refund.locator('button[type="submit"]').click();
await expect(remote(page).locator("body")).toContainText(/F\d{4}R1/u);
await expectAnswers(page, "credit");
await storeNow(page);
await page.reload({ waitUntil: "commit" });
await waitForCustomers(page);
await expectAnswers(page, "credit");

await open(page, "/ListAsiento");
const report = remote(page).locator("#formListAsiento");
await expect(report.locator("tr.clickableListRow")).toHaveCount(2);
await report.locator('input[name="query"]').fill("R1");
await report.locator('input[name="query"]').press("Enter");
await expect(report.locator("tr.clickableListRow")).toHaveCount(1);
await expect(report.locator("tr.clickableListRow")).toContainText(/F\d{4}R1/u);
