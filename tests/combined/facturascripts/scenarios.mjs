// What is particular to a plugin. Without an entry the runner takes the first edit page of a
// model that the plugin ships, fills what the form requires and searches its list.
//
//   runtime       another PHP of the Playground, when the plugin needs it
//   edit, model, list, form, fields, search, label, listQuery   the record to create
//   operation, listOperation, updateOperation    functions, when the plugin has no such form.
//                 They return { status, what, ... } and get { site, plugin, probe, open, remote,
//                 save, messages, post, assets }.
//   verify        statements read before and after the reload
//   steps         more named lists of statements for the probe, for an operation to run
//   external      why the main function of the plugin needs a service that is not here
//   dependency    what the plugin needs that a new site does not have
//   sameOnMySQL   database errors that MySQL gives too: [pattern of the statement, the proof]
//   unproven      why a passing operation does not prove the plugin's function (no such data)
//   markers       the two texts to type, when the default ones do not fit the field
//   pages, skipPages, notes
const number = (answer) => Number(answer?.[0]?.[0]);

// A page that computes a tax form: choose its options, send the form and read the page.
async function report({ open, remote, site, messages }, path, form, options, expected) {
  await open(path);
  const target = remote.locator(form).first();
  for (const [name, value] of Object.entries(options)) {
    const field = target.locator(`[name="${name}"]`).first();
    // The form can be in a dialog that is not open: it is filled and sent all the same.
    if ((await field.evaluate((element) => element.tagName)) === "SELECT") await field.selectOption(value, { force: true });
    else await field.fill(value, { force: true });
  }
  const answered = site.page.waitForResponse((response) => new URL(response.url()).pathname.endsWith(path) && response.request().resourceType() === "document", { timeout: 90_000 });
  await target.evaluate((element) => element.requestSubmit());
  const response = await answered;
  await remote.locator("body").waitFor({ state: "attached", timeout: 30_000 });
  await site.page.waitForTimeout(500);
  const shown = await messages();
  const body = (await remote.locator("body").innerText({ timeout: 10_000 }).catch(() => "")).replace(/\s+/gu, " ");
  const found = expected.filter((text) => body.includes(text));
  return { status: response.status() === 200 && !shown.crash && !shown.errors.length && found.length === expected.length ? "pass" : "fail",
    http: response.status(), options, expected, found, errors: shown.errors, crash: shown.crash ?? undefined, page_text: found.length === expected.length ? undefined : body.slice(0, 400) };
}

// A plugin that only adds files to the pages: they have to be among the files that were served.
const served = ({ assets }, pattern) => [...assets].filter(([path, status]) => pattern.test(path) && status === 200).map(([path]) => path);

const frontEnd = (pattern, what) => ({
  notes: ["front end only: the plugin has no table and no statement of its own"],
  async operation(context) {
    await context.open("/ListFacturaCliente");
    const files = served(context, pattern);
    return { status: files.length ? "pass" : "fail", what, files: files.slice(0, 6) };
  },
});

export const SCENARIOS = {
  POS: {
    runtime: "php84", edit: "EditTerminalPuntoVenta", model: "TerminalPuntoVenta", list: "ListTerminalPuntoVenta", search: { codcliente: "Muñoz" },
    notes: ["needs PHP 8.4 (min_php): on the Playground's default PHP 8.3 FacturaScripts refuses to install it, which is the same on any server"],
  },
  Backup: {
    async operation({ open, remote, site, messages }) {
      await open("/Backup");
      const answered = site.page.waitForResponse((response) => response.request().method() === "POST" && new URL(response.url()).pathname.endsWith("/Backup"), { timeout: 120_000 });
      await remote.locator(`button[onclick="createBackupAction('create-sql-file')"]`).click();
      const response = await answered;
      await remote.locator('a[href*="action=download-sql-file"]').first().waitFor({ state: "attached", timeout: 60_000 }).catch(() => {});
      const shown = await messages();
      const links = remote.locator('a[href*="action=download-sql-file"]');
      const href = (await links.count()) ? await links.first().getAttribute("href") : null;
      // Read the file as the link of the page does.
      const file = href ? await remote.locator("body").evaluate(async (body, url) => {
        const answer = await fetch(url);
        const text = await answer.text();
        return { http: answer.status, bytes: text.length, create_table: (text.match(/CREATE TABLE/gu) ?? []).length, insert_into: (text.match(/INSERT INTO/gu) ?? []).length,
          has_invoice_lines: /INSERT INTO `?lineasfacturascli/u.test(text), first_create: /CREATE TABLE[^;]{0,400}/u.exec(text)?.[0] ?? null };
      }, href) : null;
      return { status: response.status() === 200 && !shown.crash && file?.http === 200 && file.create_table > 50 && file.has_invoice_lines ? "pass" : "fail",
        what: "made a SQL backup of the database on the plugin's page and downloaded it", http: response.status(), alerts: shown.alerts.slice(0, 3), errors: shown.errors, crash: shown.crash ?? undefined, file };
    },
    async listOperation({ open, remote }) {
      await open("/Backup");
      const files = await remote.locator('a[href*="action=download-sql-file"]').count();
      return { status: files >= 1 ? "pass" : "fail", how: "the page lists the backup", files };
    },
  },
  Randomizer: {
    verify: ["SELECT COUNT(*) FROM fabricantes", "SELECT COUNT(*) FROM clientes", "SELECT COUNT(*) FROM productos", "SELECT COUNT(*) FROM albaranescli",
      "SELECT COUNT(*) FROM lineasalbaranescli", "SELECT COUNT(*) - COUNT(DISTINCT referencia) FROM variantes", // The plugin gives one document in ten a discount on the whole document, or two.
      "SELECT COUNT(*) FROM albaranescli a WHERE ABS(a.neto - (SELECT COALESCE(SUM(l.pvptotal), 0) FROM lineasalbaranescli l WHERE l.idalbaran = a.idalbaran) * (100 - a.dtopor1) / 100.0 * (100 - a.dtopor2) / 100.0) > 0.05"],
    async operation({ open, probe, messages }) {
      const before = (await probe({ step: "verify" })).answers.map(number);
      const shown = {};
      for (const kind of ["fabricantes", "clientes", "productos", "albaranescli"]) {
        const http = await open(`/Randomizer?gen=${kind}`);
        const message = await messages();
        shown[kind] = { http, crash: message.crash ?? undefined, errors: message.errors.length ? message.errors : undefined };
      }
      await open("/"); // the page asks for more every 3 seconds: leave it
      const after = (await probe({ step: "verify" })).answers.map(number);
      const grew = [0, 1, 2, 3, 4].every((index) => after[index] > before[index]);
      const sound = after[5] === 0 && after[6] === 0;
      return { status: grew && sound && Object.values(shown).every((entry) => entry.http === 200 && !entry.crash) ? "pass" : "fail",
        what: "generated manufacturers, customers, products and delivery notes", counts: { names: ["manufacturers", "customers", "products", "delivery notes", "delivery note lines", "duplicated references", "delivery notes whose net is not the sum of their lines less the discounts of the document"], before, after }, shown };
    },
    async listOperation({ open, remote }) {
      await open("/ListAlbaranCliente");
      const rows = await remote.locator("#formListAlbaranCliente tr.clickableListRow").count();
      return { status: rows >= 1 ? "pass" : "fail", how: "the delivery notes are in the core's list", rows };
    },
  },
  Modelo303: { edit: "EditRegularizacionImpuesto", model: "RegularizacionImpuesto", list: "ListRegularizacionImpuesto" },
  Modelo347: {
    notes: ["operation: the form computed from the invoices of the year, with the amount limit lowered to 1 so that the seeded customer is in it"],
    operation: (context) => report(context, "/Modelo347", 'form:has([name="examine"])', { codejercicio: "2026", examine: "invoices", amount: "1" }, ["12345678Z", "107,54"]).then((result) => ({ ...result, what: "computed Modelo 347 from the invoices of 2026" })),
  },
  Modelo130: {
    notes: ["operation: the form computed for the quarter of the seeded invoice; its income is the net of the invoice"],
    operation: (context) => report(context, "/Modelo130", 'form:has([name="period"])', { codejercicio: "2026", period: "T4" }, ["92,28"]).then((result) => ({ ...result, what: "computed Modelo 130 for the fourth quarter of 2026" })),
  },
  Modelo111: {
    unproven: "the site has no withholdings: Modelo 111 is computed without an error, on nothing",
    operation: (context) => report(context, "/Modelo111", 'form:has([name="period"])', { codejercicio: "2026", period: "T4" }, []).then((result) => ({ ...result, what: "computed Modelo 111 for the fourth quarter of 2026 (no withholdings in the data)" })),
  },
  Modelo115: { fields: { refcatastral: "9872023VH5797S0001WX" } },
  // The name of a project is fixed once it is saved: the description is what can change.
  Proyectos: { label: "descripcion" },
  Ubicaciones: { label: "aisle", markers: ["PASILLO-1", "PASILLO-2"], fields: { rack: "R2" } },
  Contratos: {
    skipPages: ["RenewContratoServicio"],
    notes: ["RenewContratoServicio is the result page of the renew action: opened without its parameters it ends in a PHP TypeError (array_filter on unserialize(null)), with no statement involved. Not opened here"],
  },
  ModelosIGIC: {
    unproven: "the seeded invoice has VAT of the peninsula, not IGIC: Modelo 420 is computed without an error, on nothing",
    operation: (context) => report(context, "/Modelo420", 'form:has([name="anyo"])', { periodo: "T4", anyo: "2026" }, []).then((result) => ({ ...result, what: "computed Modelo 420 for the fourth quarter of 2026 (no IGIC in the data)" })),
    async listOperation({ open, remote, messages }) {
      const http = await open("/ListDeclaracionIGIC");
      const shown = await messages();
      return { status: http === 200 && !shown.crash ? "pass" : "fail", how: "the list of declarations, which is empty", rows: await remote.locator("tr.clickableListRow").count() };
    },
  },
  Verifactu: {
    skipPages: ["AboutCustom"],
    notes: ["AboutCustom only answers its download action, which fetches schema files from the tax agency: its page is empty by design and is not opened"],
    external: "records are signed with a certificate and sent to the tax agency (AEAT); a requirement cannot be saved until the year is configured with them",
    sameOnMySQL: [
      [/LOCATE\('MyFiles', file_json\)/u, "its migration updates `empresas` by a column of another table: MySQL 8.4.13 and MariaDB 11.8.10 answer error 1054 to the same shape (sql-cases.json, unknown-column-errors)"],
      [/`start_codejercicio` IS NOT NULL AND `end_codejercicio` IS NOT NULL/u, "its migration reads columns that a new table never had: MySQL 8.4.13 and MariaDB 11.8.10 answer error 1054 to the same shape (sql-cases.json, unknown-column-errors)"],
    ],
  },
  Shopeame: {
    external: "the catalog comes from the Shopeame service after registering the company there",
    async operation({ open, remote, messages }) {
      const http = await open("/CatalogoProveedores");
      const shown = await messages();
      const filter = await remote.locator('[name="filter_query"]').count();
      return { status: http === 200 && !shown.crash && filter === 1 ? "pass" : "fail", what: "opened the supplier catalog, which is empty without the service", http, crash: shown.crash ?? undefined };
    },
  },
  // What its install wrote: the plugin fills this table with one statement of many rows and
  // then with one statement for each of the codes 006 to 022.
  fsRepublicaDominicana: { verify: ["SELECT COUNT(*), MIN(codigo), MAX(codigo) FROM rd_impuestosadicionales", "SELECT COUNT(*) FROM rd_impuestosadicionales WHERE codigo BETWEEN '006' AND '022'"] },
  FS2017Migrator: { dependency: "it migrates the tables of a FacturaScripts 2017 database, and a new site has none" },
  FacturaPDF1: {
    notes: ["operation: the PDF of the seeded invoice, which this plugin draws"],
    async operation({ open, remote }) {
      await open("/EditFacturaCliente?code=1");
      const file = await remote.locator("body").evaluate(async () => {
        const answer = await fetch("EditFacturaCliente?code=1&action=export&option=PDF");
        const bytes = new Uint8Array(await answer.arrayBuffer());
        return { http: answer.status, type: answer.headers.get("content-type"), bytes: bytes.length, magic: String.fromCharCode(...bytes.slice(0, 5)) };
      });
      return { status: file.http === 200 && file.magic === "%PDF-" && file.bytes > 2000 ? "pass" : "fail", what: "exported the invoice as PDF", file };
    },
  },
  QuickCreate: {
    verify: ["SELECT referencia, descripcion, precio, codimpuesto FROM productos WHERE referencia = 'QUICK-1'", "SELECT referencia, precio FROM variantes WHERE referencia = 'QUICK-1'"],
    notes: ["operation: the request that the plugin's dialog sends from a sales invoice, sent from that page"],
    async operation({ open, post, probe }) {
      await open("/EditFacturaCliente?code=1");
      const answer = await post("QuickCreateAction", { action: "create-product", referencia: "QUICK-1", descripcion: "Producto rápido ñ", precio: "4.5", codimpuesto: "IVA21", ventasinstock: "TRUE" });
      const rows = (await probe({ step: "verify" })).answers;
      const stored = JSON.stringify(rows) === JSON.stringify([[["QUICK-1", "Producto rápido ñ", "4.5", "IVA21"]], [["QUICK-1", "4.5"]]]);
      return { status: answer.status === 200 && stored ? "pass" : "fail", what: "created a product with the quick dialog's request", http: answer.status, answer: answer.text.slice(0, 300), rows: stored ? undefined : rows };
    },
    async listOperation({ open, post }) {
      await open("/EditFacturaCliente?code=1");
      const answer = await post("QuickCreateAction", { action: "get-product-options" });
      return { status: answer.status === 200 && answer.text.trim().startsWith("{") ? "pass" : "fail", how: "the options that the dialog loads (families, manufacturers, taxes)", http: answer.status, answer: answer.text.slice(0, 200) };
    },
  },
  CommandPalette: frontEnd(/CommandPalette\.(?:js|css)/u, "its script and style sheet are served with the pages"),
  MultiCompany: {
    notes: ["operation: with a second company, the sales invoices of the first are not listed in it, and are again after going back",
      "the second company is test data written by the probe: with this plugin the core's new-company form opens as an edit of the chosen company (recorded in the create stage), so it cannot be made there"],
    steps: { company: ["INSERT INTO empresas (nombre, nombrecorto, cifnif, codpais, regimeniva, personafisica) SELECT 'Segunda Empresa', 'Segunda', 'B12345674', codpais, regimeniva, personafisica FROM empresas WHERE idempresa = 1",
      "SELECT idempresa FROM empresas WHERE nombrecorto = 'Segunda'"] },
    verify: ["SELECT idempresa, nombrecorto FROM empresas ORDER BY idempresa", "SELECT idempresa, COUNT(*) FROM facturascli GROUP BY idempresa ORDER BY idempresa", "SELECT nick, idempresa FROM multicompany_user_company ORDER BY nick, idempresa"],
    prepare: (context) => selectCompany(context, "1"),
    async operation(context) {
      const { open, remote, probe } = context;
      // What the "new" button of the core's list of companies opens with the plugin active.
      await open("/ListEmpresa");
      const link = await remote.locator('a.btn-success[href*="EditEmpresa"]').first().getAttribute("href", { timeout: 10_000 });
      await open(`/${link.split("/").pop()}`);
      const form = await remote.locator("#formEditEmpresa").first().evaluate((element) => ({ action: element.querySelector('input[name="action"]')?.value, code: element.querySelector('input[name="code"]')?.value, nombre: element.querySelector('[name="nombre"]')?.value }));
      const made = (await probe({ step: "company" })).answers;
      const code = made[1]?.[0]?.[0] ?? null;
      const invoices = async () => {
        await open("/ListFacturaCliente");
        return remote.locator("#formListFacturaCliente tr.clickableListRow").count();
      };
      const second = code ? await selectCompany(context, code) : { status: "fail", error: `the second company was not written: ${JSON.stringify(made[0])}` };
      const there = second.status === "pass" ? await invoices() : null;
      const first = await selectCompany(context, "1");
      const here = first.status === "pass" ? await invoices() : null;
      return { status: there === 0 && here === 1 ? "pass" : "fail", what: "switched between two companies and listed the sales invoices in each", company: code, second, first,
        invoices_listed: { in_the_second_company: there, in_the_first_company: here }, new_company_form_of_the_core: form };
    },
    async listOperation({ open, remote }) {
      const http = await open("/ListMultiCompanyUserCompany");
      const rows = await remote.locator("tr.clickableListRow").count();
      return { status: http === 200 ? "pass" : "fail", how: "the plugin's list of which user sees which company", rows };
    },
  },
  NeoTheme: frontEnd(/neotheme\.(?:css|js)/iu, "the files of the theme are served with the pages"),
  // The plugin adds a column to the core's table of users and a field to its form.
  Bootemas: {
    verify: ["SELECT nick, bootema FROM users ORDER BY nick"],
    operation: (context) => chooseTheme(context, "darkly"),
    updateOperation: (context) => chooseTheme(context, "flatly"),
    async listOperation({ open, remote }) {
      await open("/EditUser?code=admin");
      const shown = await remote.locator('#formEditUser [name="bootema"]').first().inputValue();
      return { status: shown === "darkly" ? "pass" : "fail", how: "the user's form shows the theme again", shown };
    },
  },
};

// MultiCompany sends every page to its own until the user chooses a company there.
async function selectCompany({ open, remote, site }, id) {
  await open("/SelectCompany");
  const form = remote.locator(`form:has(input[name="idempresa"][value="${id}"])`).first();
  if ((await form.count()) === 0) return { status: "fail", error: `the page has no company ${id} to choose` };
  const answered = site.page.waitForResponse((response) => response.request().method() === "GET" && response.request().resourceType() === "document" && site.appPath(new URL(response.url())) !== null, { timeout: 60_000 });
  await form.evaluate((element) => element.requestSubmit());
  const response = await answered;
  await remote.locator("body").waitFor({ state: "attached", timeout: 30_000 });
  return { status: response.status() === 200 && !/SelectCompany/u.test(response.url()) ? "pass" : "fail", what: `chose company ${id}`, landed: new URL(response.url()).pathname.split("/").pop() };
}

async function chooseTheme(context, theme) {
  const { open, remote, save, probe } = context;
  await open("/EditUser?code=admin");
  const form = remote.locator("#formEditUser").first();
  await form.locator('[name="bootema"]').first().selectOption(theme);
  const saved = await save(() => form.locator('button[type="submit"].btn-primary:not([onclick])').first().click(), /correctamente/u);
  const rows = (await probe({ step: "verify" })).answers[0];
  await open("/EditUser?code=admin");
  const files = served(context, new RegExp(`bootswatch/dist/${theme}/`, "u"));
  const stored = JSON.stringify(rows) === JSON.stringify([["admin", theme]]);
  return { status: saved.ui === "pass" && stored && files.length ? "pass" : "fail", what: `chose the theme ${theme} in the user's form`, ui: saved.ui, database: stored ? "pass" : "fail", rows: stored ? undefined : rows, files: files.slice(0, 3), errors: saved.errors };
}
