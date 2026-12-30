// The seed of a site and a record of the plugin ServiceRenewals through its own form, for the
// checks that several-plugins.mjs and upgrade.mjs have in common.
import { INVOICE, open, remote, save } from "./lib.mjs";

export const SEED = {
  customers: [{ codcliente: "000001", nombre: "José Muñoz", cifnif: "12345678Z" }],
  products: INVOICE.products.map(([referencia, descripcion, precio, codimpuesto]) => ({ referencia, descripcion, precio: Number(precio), codimpuesto, ventasinstock: true })),
};

export async function newRenewal(site, title, identifier, more = {}) {
  await open(site, "/EditServiceRenewal");
  const frame = remote(site);
  const form = frame.locator("#formEditServiceRenewal").first();
  for (const [name, value] of Object.entries({ title, service_identifier: identifier, expiration_date: "2027-03-15", ...more })) await form.locator(`[name="${name}"]`).first().fill(value, { force: true });
  // The customer and the product are searched on the server and picked from the list.
  for (const [field, term] of [["codcustomer", "Muñoz"], ["idproduct", "Pan"]]) {
    const box = form.locator(`input.widget-autocomplete[data-field="${field}"]`).first();
    await box.click();
    await box.pressSequentially(term, { delay: 40 });
    const item = frame.locator("ul.ui-autocomplete li.ui-menu-item").filter({ visible: true }).first();
    await item.waitFor({ timeout: 20_000 });
    await item.click();
  }
  return save(site, () => form.locator('button[type="submit"].btn-primary:not([onclick])').first().click({ force: true }), /correctamente|successfully/u, 20_000);
}
