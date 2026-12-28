// An extra transaction in the real FacturaScripts UI, with synthetic bookkeeping.
STEPS.purchase = [
  [
    "SELECT codproveedor, numproveedor, neto, totaliva, total FROM facturasprov",
    [["000001", "SQ-123", "19.99", "4.2", "24.19"]],
  ],
  [
    "SELECT p.codsubcuenta, p.debe, p.haber FROM partidas p JOIN facturasprov f ON f.idasiento = p.idasiento ORDER BY p.codsubcuenta",
    [
      ["4000000001", "0", "24.19"],
      ["4720000021", "4.2", "0"],
      ["6000000000", "19.99", "0"],
    ],
  ],
];

test("a purchase persists the supplier, VAT and balanced ledger", async ({ page, baseURL }) => {
  await boot(page, baseURL, [{ codproveedor: "000001", nombre: "Café de prueba", cifnif: "12345678Z" }]);
  await expectAnswers(page, "barcodes");
  await open(page, "/EditFacturaProveedor?codproveedor=000001");
  const form = remote(page).locator('form[name="purchasesForm"]');
  await form.locator('input[name="numproveedor"]').fill("SQ-123");
  await form.locator('input[name="fastli"]').fill("0001");
  await form.locator('input[name="fastli"]').press("Enter");
  await expect(form.locator('input[name="cantidad_n1"]')).toHaveValue("1");
  const price = form.locator('input[name="pvpunitario_n1"]');
  await price.fill("");
  await price.pressSequentially("19.99");
  await expect(form.locator('input[name="linetotal_n1"]')).toHaveValue("24.19");
  await form.getByRole("button", { name: "Guardar" }).last().click();
  await expect(form.locator('input[name="code"]')).toHaveValue(/^\d+$/u);
  await expectAnswers(page, "purchase");
  await storeNow(page);
  await page.reload({ waitUntil: "commit" });
  await waitForCustomers(page);
  await expectAnswers(page, "purchase");
});
