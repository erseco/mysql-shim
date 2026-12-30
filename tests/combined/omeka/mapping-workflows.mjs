// Spatial modules of Omeka S, each on its own fresh browser site, with the
// exact SQL that Doctrine sends (aliases, bound values, types) and the error
// of every request that fails.
//
//   node mapping-workflows.mjs --arm <arm> --base http://127.0.0.1:8285 --name b0 \
//        --manifest modules.json --artifacts <directory of ZIPs> --out <directory> [--only mapping,geometry,cartography]
//
// Mapping: features created, edited, copied from coordinates twice, searched
// by radius, read back through the API, the public pages and the tables,
// before and after a reload. DataTypeGeometry and Cartography are exercised
// separately: nothing is inferred for them from Mapping.
//
// The address search of Mapping asks a geocoder. Its answers here are the
// captured ones of captured/nominatim.json, never the live service.
import { existsSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { isDeepStrictEqual } from "node:util";
import { failure, inputUrl, launch, libraryProof, loadManifest, moduleAction, observer, openSite, options, prepareInputs, writeJson } from "./harness.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const given = options({ only: "mapping,geometry,cartography" });
const { byName, withDependencies } = loadManifest(given.manifest);
const geocoder = JSON.parse(readFileSync(join(here, "captured/nominatim.json"), "utf8"));
const captured = {
  "https://nominatim.openstreetmap.org/search": (target) => ({
    body: JSON.stringify(geocoder.addresses[target.searchParams.get("q")] ?? []),
    type: "application/json",
  }),
};
const browser = await launch(given.arm, given.browser);
const results = {};

// One site with the modules a workflow needs; the last one is only downloaded,
// so that its installation is seen with the statement trace on.
async function open(target, slug) {
  const names = withDependencies(target);
  prepareInputs(given.arm, { artifacts: given.artifacts, files: names.map((name) => byName.get(name).artifact_file) });
  const site = await openSite(browser, {
    arm: given.arm,
    base: given.base,
    captured,
    blueprint: {
      modules: [
        observer(given.base),
        ...names.map((name) => ({ name, source: inputUrl(given.base, byName.get(name).artifact_file), ...(name === target ? { state: "download" } : {}) })),
      ],
      sites: [{ title: "Map Site", slug, setAsDefault: true }],
      "x-playground": { landingPage: "/admin" },
    },
  });
  const admin = await site.probe({ do: "apikey", email: "admin@example.com" });
  const credentials = `key_identity=${admin.identity}&key_credential=${admin.credential}`;
  const api = async (method, path, { json, anonymous = false } = {}) => {
    const response = await site.request(`/api/${path}${anonymous ? "" : (path.includes("?") ? "&" : "?") + credentials}`, { method, json });
    let body = null;
    try {
      body = JSON.parse(response.text);
    } catch {
      body = null;
    }
    return { status: response.status, total: response.total === null ? null : Number(response.total), body, text: body ? undefined : response.text.replace(/\s+/gu, " ").slice(0, 300) };
  };
  const checks = [];
  // Run one step between two drains of the observer, and keep its statements.
  const step = async (id, description, pattern, run) => {
    await site.drain(true);
    let outcome;
    try {
      outcome = await run();
    } catch (error) {
      outcome = { observed: { thrown: String(error.message) }, ok: false };
    }
    const drained = await site.drain();
    const check = {
      id,
      description,
      ...outcome,
      sql: drained.trace.filter((row) => pattern.test(row.sql)).map(({ sql, params, types }) => ({ sql, params, types })),
      failed_sql: drained.failed.map(({ request, sql, params, types }) => ({ request: request.replace(/key_(identity|credential)=[^&\s]*/gu, "key_$1=…"), sql, params, types })),
      exceptions: drained.exceptions.map(({ where, chain }) => ({ where, chain })),
      php_errors: drained.php.map(({ level, message, at }) => ({ level, message, at })),
    };
    checks.push(check);
    console.log(`${check.ok === true ? "ok      " : check.ok === false ? "FAIL    " : "recorded"} ${target} ${id}${check.exceptions.length ? ` — ${check.exceptions[0].chain.at(-1).message.split("\n").at(-1).slice(0, 160)}` : ""}`);
    return check;
  };
  return { site, api, step, checks, names };
}

const literal = (value) => ({ type: "literal", property_id: "auto", "@value": value });
const finish = async (target, { site, checks, names }, extra = {}) => {
  results[target] = {
    modules: Object.fromEntries(names.map((name) => [name, byName.get(name).artifact_version])),
    library: { ...(await libraryProof(site)), extensions: undefined },
    network: { blocked: site.network.blocked(), served_locally: site.network.captured() },
    console_errors: site.consoleErrors,
    summary: {
      checks: checks.length,
      failed: checks.filter((check) => check.ok === false).map((check) => check.id),
      with_failed_sql: checks.filter((check) => check.failed_sql.length || check.exceptions.length).map((check) => check.id),
    },
    ...extra,
    checks,
  };
  await site.close();
};

// Ask each spatial function alone on the stored points: answered or refused,
// with the server's message. Nothing here is expected: it is a record.
const eachFunction = (step, site, table, column, calls) =>
  step("functions/each", `Each spatial function on the points of ${table}: answered or refused`, /\bST_|\bMBR/iu, async () => {
    const answers = await site.sql(calls.map((call) => `SELECT COUNT(*), COUNT(${call}) FROM ${table} WHERE ST_GeometryType(${column}) = 'POINT'`));
    const observed = calls.map((call, i) => ({ call, answered: Boolean(answers[i].rows), rows: answers[i].rows ?? null, error: answers[i].error ? { code: answers[i].error.code, sqlstate: answers[i].error.sqlstate, message: answers[i].error.message } : null }));
    return { observed, refused: observed.filter((one) => !one.answered).map((one) => one.call), ok: null };
  });

// MySQL 8 reads and prints the text of a value with SRID 4326 latitude first.
// With SRID 0 the text is as it was written: that is what MariaDB keeps (its
// ST_SRID takes one argument, so the module's UPDATE to 4326 fails there).
const asStored = (wkt, srid) => (Number(srid) === 4326 ? wkt.replace(/(-?[\d.]+) (-?[\d.]+)/gu, "$2 $1") : wkt);

// ---- Mapping ------------------------------------------------------------------

if (given.only.includes("mapping")) {
  const opened = await open("Mapping", "map");
  const { site, api, step } = opened;
  const SPATIAL = /mapping|\bST_|\bMBR|geograph/iu;
  const featureRows = () =>
    site.sql([
      "SELECT id, item_id, media_id, label, ST_GeometryType(geography), ST_AsText(geography), ST_SRID(geography) FROM mapping_feature ORDER BY id",
      "SELECT id, item_id, bounds FROM mapping ORDER BY id",
    ]);

  await step("install", "Install Mapping from the admin module page", SPATIAL, async () => {
    const installed = await moduleAction(site, "install", "Mapping");
    const tables = await site.sql(["SHOW COLUMNS FROM mapping_feature", "SHOW COLUMNS FROM mapping", "SHOW CREATE TABLE mapping_feature"]);
    return { observed: { ...installed, columns: tables.map((answer) => answer.rows ?? answer) }, ok: installed.state === "active" && !installed.problem && tables.every((answer) => answer.rows) };
  });

  const spatialProperty = (await api("GET", "properties?term=dcterms:spatial")).body[0]["o:id"];
  const siteId = (await api("GET", "sites")).body[0]["o:id"];
  const item = {};
  for (const [key, title, coordinates] of [
    ["santaCruz", "Santa Cruz harbour", null],
    ["laLaguna", "La Laguna university", null],
    ["madrid", "Madrid archive", null],
    ["reykjavik", "Reykjavik library", null],
    ["copy", "Coordinates in a value", "28.4636,-16.2518"],
    ["plain", "No place", null],
  ]) {
    const created = await api("POST", "items", { json: { "o:site": [{ "o:id": siteId }], "dcterms:title": [literal(title)], ...(coordinates ? { "dcterms:spatial": [literal(coordinates)] } : {}) } });
    item[key] = created.body["o:id"];
  }
  const titleOf = Object.fromEntries(Object.entries(item).map(([key, id]) => [id, key]));

  // Coordinates are [longitude, latitude], as GeoJSON and the module write them.
  const wanted = [
    ["santaCruz", "Santa Cruz point", "Point", [-16.2518, 28.4636]],
    ["laLaguna", "La Laguna point", "Point", [-16.3159, 28.4874]],
    ["laLaguna", "La Laguna line", "LineString", [[-16.32, 28.48], [-16.3, 28.5]]],
    ["laLaguna", "North Tenerife area", "Polygon", [[[-16.4, 28.4], [-16.2, 28.4], [-16.2, 28.6], [-16.4, 28.6], [-16.4, 28.4]]]],
    ["madrid", "Madrid point", "Point", [-3.7038, 40.4168]],
    ["reykjavik", "Reykjavik point", "Point", [-21.9426, 64.1466]],
  ];
  const feature = {};
  await step("create/api", "POST /api/mapping_features: three points, a line and a polygon, then one more point", SPATIAL, async () => {
    const statuses = [];
    for (const [key, label, type, coordinates] of wanted) {
      const created = await api("POST", "mapping_features", {
        json: { "o:item": { "o:id": item[key] }, "o:label": label, "o-module-mapping:geography-type": type, "o-module-mapping:geography-coordinates": coordinates },
      });
      statuses.push({ label, status: created.status, error: created.body?.errors ?? created.text ?? null });
      if (created.body?.["o:id"]) feature[label] = created.body["o:id"];
    }
    const [rows] = await featureRows();
    return { observed: { statuses, rows: rows.rows ?? rows }, ok: statuses.every((s) => s.status === 200) && rows.rows?.length === wanted.length };
  });

  await step("create/item-form", "The admin item form saves a marker and the map bounds with the item", SPATIAL, async () => {
    const sent = await site.submit(`/admin/item/${item.plain}/edit`, {
      set: { values_json: JSON.stringify({ "dcterms:title": [{ type: "literal", property_id: 1, "@value": "No place", is_public: "1" }] }) },
      add: [
        ["o-module-mapping:feature[0][o:label]", "Marker from the form"],
        ["o-module-mapping:feature[0][o-module-mapping:geography-type]", "Point"],
        ["o-module-mapping:feature[0][o-module-mapping:geography-coordinates]", "[-15.4134,28.0997]"],
        ["o-module-mapping:mapping[o-module-mapping:bounds]", "-16.5,27.9,-15.3,28.6"],
      ],
    });
    const rows = await site.sql([
      { sql: "SELECT label, ST_AsText(geography) FROM mapping_feature WHERE item_id = ?", params: [item.plain] },
      { sql: "SELECT bounds FROM mapping WHERE item_id = ?", params: [item.plain] },
      { sql: "SELECT title FROM resource WHERE id = ?", params: [item.plain] },
    ]);
    return {
      observed: { form_found: Boolean(sent.form), status: sent.sent?.status, landed: sent.sent?.path, problem: sent.sent ? failure(sent.sent) : failure(sent.page), rows: rows.map((answer) => answer.rows ?? answer) },
      ok: isDeepStrictEqual(rows[0].rows, [["Marker from the form", "POINT(-15.4134 28.0997)"]]) && isDeepStrictEqual(rows[1].rows, [["-16.5,27.9,-15.3,28.6"]]) && isDeepStrictEqual(rows[2].rows, [["No place"]]),
    };
  });

  await step("read/api", "GET /api/mapping_features, by item, and the item's own JSON-LD", SPATIAL, async () => {
    const all = await api("GET", "mapping_features?per_page=100&sort_by=id&sort_order=asc");
    const ofItem = await api("GET", `mapping_features?item_id=${item.laLaguna}&sort_by=id&sort_order=asc`);
    const owner = await api("GET", `items/${item.laLaguna}`);
    const shape = (list) => list?.map?.((f) => [f["o:label"], f["o-module-mapping:geography-type"], f["o-module-mapping:geography-coordinates"]]);
    return {
      observed: { all: shape(all.body), status: all.status, of_item: shape(ofItem.body), item_features: owner.body?.["o-module-mapping:feature"]?.length ?? null },
      ok: all.status === 200 && isDeepStrictEqual(shape(all.body)?.slice(0, wanted.length), wanted.map(([, label, type, coordinates]) => [label, type, coordinates])) && ofItem.body?.length === 3 && owner.body?.["o-module-mapping:feature"]?.length === 3,
    };
  });

  await step("edit/api", "PATCH /api/mapping_features/<id>: new label and coordinates", SPATIAL, async () => {
    const id = feature["Madrid point"];
    const patched = await api("PATCH", `mapping_features/${id}`, { json: { "o:label": "Madrid, moved", "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [-3.7, 40.42] } });
    const rows = await site.rows("SELECT label, ST_AsText(geography), ST_X(geography), ST_Y(geography) FROM mapping_feature WHERE id = ?", [id]);
    return { observed: { status: patched.status, error: patched.body?.errors ?? patched.text ?? null, rows }, ok: patched.status === 200 && isDeepStrictEqual(rows, [["Madrid, moved", "POINT(-3.7 40.42)", -3.7, 40.42]]) };
  });

  // Copy coordinates: the module looks for a marker within 0.00001 degrees of
  // each coordinate before it adds one, so a second run must add nothing.
  const copyRequest = { mapping_copy_coordinates: { copy_action: "by_item_property", property: spatialProperty, order: "latlng", delimiter: "," } };
  for (const run of [1, 2]) {
    await step(`copy-coordinates/api/run-${run}`, `PATCH /api/items/<id> with mapping_copy_coordinates (run ${run}): one marker for the item, never two`, SPATIAL, async () => {
      const patched = await api("PATCH", `items/${item.copy}`, { json: copyRequest });
      const rows = await site.rows("SELECT ST_AsText(geography) FROM mapping_feature WHERE item_id = ? ORDER BY id", [item.copy]);
      return { observed: { status: patched.status, error: patched.body?.errors ?? patched.text ?? null, features_of_item: rows }, ok: patched.status === 200 && isDeepStrictEqual(rows, [["POINT(-16.2518 28.4636)"]]) };
    });
  }
  for (const run of [1, 2]) {
    await step(`copy-coordinates/batch-edit/run-${run}`, `The admin batch edit of two items with "Copy coordinates to markers" (run ${run})`, SPATIAL, async () => {
      const ids = [item.copy, item.plain];
      const sent = await site.submit("/admin/item/batch-edit", {
        first: ids.map((id) => ["resource_ids[]", String(id)]),
        select: "form#batch-edit-item, form[action*='batch-edit'], form",
        set: {
          "mapping_copy_coordinates[copy_action]": "by_item_property",
          "mapping_copy_coordinates[property]": String(spatialProperty),
          "mapping_copy_coordinates[order]": "latlng",
          "mapping_copy_coordinates[delimiter]": ",",
          batch_update: "1",
        },
        add: ids.map((id) => ["resource_ids[]", String(id)]),
        remove: ["resource_ids[]"],
      });
      const rows = await site.rows("SELECT item_id, ST_AsText(geography) FROM mapping_feature WHERE item_id IN (?, ?) ORDER BY id", ids);
      const jobs = await site.rows("SELECT id, status, class FROM job ORDER BY id DESC LIMIT 1");
      return {
        observed: { form_found: Boolean(sent.form), fields: sent.form?.fields.map(([name]) => name).filter((name) => /mapping/u.test(name)), status: sent.sent?.status, problem: sent.sent ? failure(sent.sent) : failure(sent.page), job: jobs[0] ?? null, features: rows },
        ok: Boolean(sent.sent) && !failure(sent.sent) && rows.filter(([id]) => id === item.copy).length === 1,
      };
    });
  }

  // Radius search. The geocoder's captured answer is the centre.
  const labels = (list) => list?.map?.((f) => f["o:label"] ?? "(no label)").sort();
  const names = (list) => list?.map?.((i) => titleOf[i["o:id"]]).sort();
  const tenerife = "Santa Cruz de Tenerife";
  for (const [id, address, radius, unit, expected] of [
    ["near-20km", tenerife, 20, "km", ["(no label)", "La Laguna line", "La Laguna point", "North Tenerife area", "Santa Cruz point"]],
    ["near-2km", tenerife, 2, "km", ["(no label)", "North Tenerife area", "Santa Cruz point"]],
    ["near-3miles", tenerife, 3, "miles", ["(no label)", "North Tenerife area", "Santa Cruz point"]],
    ["far-reykjavik-50km", "Reykjavik", 50, "km", ["Reykjavik point"]],
    ["unknown-address", "Nowhere at all", 50, "km", []],
  ]) {
    await step(`radius/features/${id}`, `GET /api/mapping_features?address=${address}&radius=${radius}&radius_unit=${unit}`, SPATIAL, async () => {
      const found = await api("GET", `mapping_features?${new URLSearchParams({ address, radius: String(radius), radius_unit: unit, per_page: "100" })}`);
      return { observed: { status: found.status, total: found.total, labels: labels(found.body), error: found.body?.errors ?? found.text ?? null }, expected, ok: found.status === 200 && isDeepStrictEqual(labels(found.body), expected) };
    });
  }
  for (const [id, address, radius, expected] of [
    ["near-20km", tenerife, 20, ["copy", "laLaguna", "santaCruz"]],
    ["near-2km", tenerife, 2, ["copy", "laLaguna", "santaCruz"]],
    ["far-reykjavik-50km", "Reykjavik", 50, ["reykjavik"]],
  ]) {
    await step(`radius/items/${id}`, `GET /api/items?mapping_address=${address}&mapping_radius=${radius}&mapping_radius_unit=km`, SPATIAL, async () => {
      const found = await api("GET", `items?${new URLSearchParams({ mapping_address: address, mapping_radius: String(radius), mapping_radius_unit: "km", per_page: "100" })}`);
      return { observed: { status: found.status, total: found.total, items: names(found.body), error: found.body?.errors ?? found.text ?? null }, expected, ok: found.status === 200 && isDeepStrictEqual(names(found.body), expected) };
    });
  }
  await step("filter/has-features", "GET /api/items?has_features=1 and =0 (no spatial function)", SPATIAL, async () => {
    const withFeatures = await api("GET", "items?has_features=1&per_page=100");
    const without = await api("GET", "items?has_features=0&per_page=100");
    return { observed: { with: names(withFeatures.body), without: names(without.body), statuses: [withFeatures.status, without.status] }, ok: withFeatures.status === 200 && without.status === 200 && names(withFeatures.body)?.length + names(without.body)?.length === Object.keys(item).length };
  });

  // The pages that people see.
  for (const [id, path] of [
    ["admin/item-with-map", `/admin/item/${item.laLaguna}`],
    ["admin/browse-by-radius", `/admin/item?${new URLSearchParams({ mapping_address: tenerife, mapping_radius: "20", mapping_radius_unit: "km" })}`],
    ["site/item-with-map", `/s/map/item/${item.laLaguna}`],
    ["site/map-browse", "/s/map/mapping/index/browse"],
    ["site/map-browse-by-radius", `/s/map/mapping/index/browse?${new URLSearchParams({ mapping_address: tenerife, mapping_radius: "20", mapping_radius_unit: "km" })}`],
    ["site/features-json", `/s/map/mapping/index/get-features?${new URLSearchParams({ items_query: "{}", features_query: "{}", features_page: "1" })}`],
    ["site/features-json-by-radius", `/s/map/mapping/index/get-features?${new URLSearchParams({ items_query: "{}", features_query: JSON.stringify({ address: tenerife, radius: "20", radius_unit: "km" }), features_page: "1" })}`],
  ]) {
    await step(`pages/${id}`, `GET ${decodeURIComponent(path)}`, SPATIAL, async () => {
      const response = await site.request(path);
      let features = null;
      if (/json/u.test(response.type)) {
        try {
          features = JSON.parse(response.text).length;
        } catch {
          features = null;
        }
      }
      return { observed: { status: response.status, problem: failure(response), bytes: response.text.length, features, has_map: /mapping-map|leaflet/iu.test(response.text) }, ok: failure(response) === null };
    });
  }

  // The map blocks of a site page; the grouped one computes hulls and centroids.
  await step("blocks/site-page", "A site page with the blocks mappingMap, mappingMapQuery and mappingMapGroups, then its public view", SPATIAL, async () => {
    const created = await api("POST", "site_pages", {
      json: {
        "o:site": { "o:id": siteId },
        "o:slug": "maps",
        "o:title": "Maps",
        "o:block": [
          { "o:layout": "mappingMap", "o:data": {}, "o:attachment": [{ "o:item": { "o:id": item.santaCruz } }, { "o:item": { "o:id": item.laLaguna } }] },
          { "o:layout": "mappingMapQuery", "o:data": { query: "" } },
          { "o:layout": "mappingMapGroups", "o:data": { groups: { type: "properties_ex", feature_type: "polygon", type_data: { property_ids: [1] }, filter_data: {} } } },
        ],
      },
    });
    const view = created.status === 200 ? await site.request("/s/map/page/maps") : null;
    return {
      observed: { status: created.status, error: created.body?.errors ?? created.text ?? null, page_status: view?.status ?? null, problem: view ? failure(view) : null, map_blocks_in_page: view ? (view.text.match(/class="mapping-block/gu) ?? []).length : null },
      ok: created.status === 200 && view !== null && failure(view) === null,
    };
  });
  await step("blocks/st-collect-probe", "SELECT ST_COLLECT(null): how the grouped map block decides whether the server can group (the block prints nothing when it fails)", SPATIAL, async () => {
    const [answer] = await site.sql(["SELECT ST_COLLECT(null)"]);
    return { observed: answer, ok: Boolean(answer.rows) };
  });
  // The statements of MapGroups::getGroupsPropertyEx for both feature types,
  // sent as the block sends them once the check above succeeds.
  for (const [kind, select] of [
    ["polygon", "ST_AsGeoJSON(ST_ConvexHull(ST_Collect(geography)))"],
    ["point", "ST_AsGeoJSON(ST_Centroid(ST_ConvexHull(ST_Collect(geography))))"],
  ]) {
    await step(`blocks/group-query-${kind}`, `The grouped map block's statement for ${kind} groups, by property`, SPATIAL, async () => {
      const [answer] = await site.sql([
        {
          sql: `SELECT COUNT(DISTINCT item.id) AS count, value.property_id, ${select} AS geography FROM mapping_feature INNER JOIN item ON mapping_feature.item_id = item.id INNER JOIN value ON item.id = value.resource_id INNER JOIN item_site ON item.id = item_site.item_id INNER JOIN resource ON item.id = resource.id WHERE value.property_id IN (1) AND item_site.site_id = ? AND resource.is_public = 1 GROUP BY value.property_id`,
          params: [siteId],
        },
      ]);
      return { observed: answer, ok: Boolean(answer.rows) };
    });
  }

  // Spatial functions asked one by one on the stored features.
  const functions = [
    "ST_AsText(geography)", "ST_AsBinary(geography)", "ST_GeometryType(geography)", "ST_SRID(geography)", "ST_X(geography)", "ST_Y(geography)",
    "ST_AsGeoJSON(geography)", "ST_Intersects(ST_GeomFromText('POINT(-16.2518 28.4636)'), geography)",
    "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), 0.1), geography)",
    "ST_Contains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'), geography)",
    "ST_Within(geography, ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'))",
    "ST_Distance(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), geography)",
    "ST_Distance_Sphere(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), geography)",
    "ST_Centroid(geography)", "ST_Envelope(geography)", "ST_ConvexHull(geography)", "ST_Buffer(geography, 0.01)", "ST_Length(geography)", "ST_Area(geography)",
    "MBRContains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'), geography)", "MBRIntersects(ST_GeomFromText('POINT(-16.2518 28.4636)'), geography)",
  ];
  await eachFunction(step, site, "mapping_feature", "geography", functions);

  const before = await featureRows();
  await site.reload();
  const after = await featureRows();
  opened.checks.push({ id: "reload/tables", description: "mapping_feature and mapping read before the reload and after it", observed: { features: after[0].rows?.length ?? null, mappings: after[1].rows?.length ?? null }, ok: isDeepStrictEqual(before, after) && Boolean(after[0].rows), sql: [], failed_sql: [], exceptions: [], php_errors: [] });
  console.log(`${isDeepStrictEqual(before, after) ? "ok      " : "FAIL    "} Mapping reload/tables`);
  await step("reload/read", "GET /api/mapping_features after the reload", SPATIAL, async () => {
    const all = await api("GET", "mapping_features?per_page=100");
    return { observed: { status: all.status, features: all.body?.length ?? null }, ok: all.status === 200 && all.body?.length === after[0].rows?.length };
  });
  await finish("Mapping", opened, { geocoder: { source: geocoder.source, captured_utc: geocoder.captured_utc, note: geocoder.note } });
}

// ---- DataTypeGeometry ---------------------------------------------------------

// Coordinates of a WKT text, and what the searches should find, computed here
// from the rows that the module stored: plain geometry, not an observation of
// MySQL. Polygons count by their vertices, which is exact for the far ones used.
const vertices = (wkt) => [...wkt.matchAll(/(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)/gu)].map(([, x, y]) => [Number(x), Number(y)]);
const inBox = (wkt, [x1, y1, x2, y2]) => vertices(wkt).every(([x, y]) => x >= Math.min(x1, x2) && x <= Math.max(x1, x2) && y >= Math.min(y1, y2) && y <= Math.max(y1, y2));
const sphere = ([lon1, lat1], [lon2, lat2]) => {
  const rad = Math.PI / 180;
  const a = Math.sin(((lat2 - lat1) * rad) / 2) ** 2 + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.sin(((lon2 - lon1) * rad) / 2) ** 2;
  return 2 * 6370986 * Math.asin(Math.sqrt(a));
};
const flat = ([x1, y1], [x2, y2]) => Math.hypot(x2 - x1, y2 - y1);

if (given.only.includes("geometry")) {
  const opened = await open("DataTypeGeometry", "geo");
  const { site, api, step } = opened;
  const SPATIAL = /data_type_geo|\bST_|\bMBR|\bPoint\(/iu;
  const stored = async () => {
    const answers = await site.sql([
      "SELECT resource_id, property_id, ST_AsText(value), ST_SRID(value) FROM data_type_geography ORDER BY id",
      "SELECT resource_id, property_id, ST_AsText(value), ST_SRID(value) FROM data_type_geometry ORDER BY id",
      "SELECT resource_id, type, value FROM value WHERE type LIKE 'geo%' ORDER BY id",
    ]);
    return { geography: answers[0].rows ?? answers[0], geometry: answers[1].rows ?? answers[1], values: answers[2].rows ?? answers[2] };
  };

  await step("install", "Install DataTypeGeometry from the admin module page (tables with SPATIAL indexes)", SPATIAL, async () => {
    const installed = await moduleAction(site, "install", "DataTypeGeometry");
    const tables = await site.sql(["SHOW CREATE TABLE data_type_geography", "SHOW CREATE TABLE data_type_geometry", "SHOW INDEX FROM data_type_geography"]);
    return { observed: { ...installed, tables: tables.map((answer) => answer.rows ?? answer) }, ok: installed.state === "active" && !installed.problem && tables.every((answer) => answer.rows) };
  });
  await step("configure/page", "GET the module's configuration page (it counts geometries outside the globe with ST_Centroid)", SPATIAL, async () => {
    const page = await site.request("/admin/module/configure?id=DataTypeGeometry");
    return { observed: { status: page.status, problem: failure(page) }, ok: failure(page) === null };
  });

  const item = {};
  const value = (type, text) => ({ type, property_id: "auto", "@value": text });
  const create = async (key, title, values) => {
    const created = await api("POST", "items", { json: { "dcterms:title": [literal(title)], ...values } });
    if (created.body?.["o:id"]) item[key] = created.body["o:id"];
    return { key, status: created.status, error: created.body?.errors ?? created.text ?? null };
  };
  const keyOf = (id) => Object.entries(item).find(([, one]) => one === id)?.[0] ?? `#${id}`;
  await step("create/points", "POST /api/items with values of the types geography, geography:coordinates, geometry, geometry:coordinates and geometry:position", SPATIAL, async () => {
    const statuses = [
      await create("santaCruz", "Santa Cruz", { "dcterms:spatial": [value("geography", "POINT(-16.2518 28.4636)")] }),
      await create("laLaguna", "La Laguna", { "dcterms:spatial": [value("geography:coordinates", "28.4874,-16.3159")] }),
      await create("madrid", "Madrid", { "dcterms:spatial": [value("geography", "POINT(-3.7038 40.4168)")] }),
      await create("planNear", "Plan, near", { "dcterms:spatial": [value("geometry", "POINT(5 5)")] }),
      await create("planFar", "Plan, far", { "dcterms:spatial": [value("geometry", "POINT(500 500)")] }),
      await create("planCoordinates", "Plan, coordinates", { "dcterms:spatial": [value("geometry:coordinates", "3,4")] }),
      await create("planPosition", "Plan, position", { "dcterms:spatial": [value("geometry:position", "12,34")] }),
    ];
    const rows = await stored();
    return { observed: { statuses, ...rows }, ok: statuses.every((one) => one.status === 200) && Array.isArray(rows.geography) && rows.geography.length >= 2 && Array.isArray(rows.geometry) && rows.geometry.length >= 2 };
  });

  // One search of /api/items?geo[...] and what plain geometry expects of it.
  const search = (id, description, params, table, expect) =>
    step(`search/${id}`, `GET /api/items?${decodeURIComponent(new URLSearchParams(params))} — ${description}`, SPATIAL, async () => {
      const rows = (await stored())[table];
      const expected = Array.isArray(rows) ? [...new Set(rows.filter(([, , wkt]) => expect(wkt)).map(([id]) => keyOf(id)))].sort() : null;
      const found = await api("GET", `items?${new URLSearchParams({ ...params, per_page: "100" })}`);
      const observed = found.body?.map?.((one) => keyOf(one["o:id"])).sort() ?? null;
      return { observed: { status: found.status, total: found.total, items: observed, error: found.body?.errors ?? found.text ?? null }, expected, ok: found.status === 200 && isDeepStrictEqual(observed, expected) };
    });
  const centre = [-16.2507843, 28.467178];
  const around = (radius) => ({ "geo[around][latitude]": String(centre[1]), "geo[around][longitude]": String(centre[0]), "geo[around][radius]": String(radius), "geo[around][unit]": "km" });
  const nearPoint = (km) => (wkt) => /^POINT/u.test(wkt) && sphere(centre, vertices(wkt)[0]) <= km * 1000;
  await search("geography/around-20km", "points within 20 km on the sphere", around(20), "geography", nearPoint(20));
  await search("geography/around-2km", "points within 2 km on the sphere", around(2), "geography", nearPoint(2));
  await search("geography/around-2000km", "points within 2000 km on the sphere", around(2000), "geography", nearPoint(2000));
  await search("geometry/around-xy-3", "plane points at most 3 from (5,5)", { "geo[around][x]": "5", "geo[around][y]": "5", "geo[around][radius]": "3" }, "geometry", (wkt) => Math.min(...vertices(wkt).map((one) => flat([5, 5], one))) <= 3);
  await search("geometry/box", "plane geometries inside the box 0,0 20,20", { "geo[box][0]": "0", "geo[box][1]": "0", "geo[box][2]": "20", "geo[box][3]": "20" }, "geometry", (wkt) => inBox(wkt, [0, 0, 20, 20]));
  await search("geometry/zone", "plane geometries inside a WKT polygon", { "geo[zone]": "POLYGON((0 0,20 0,20 20,0 20,0 0))" }, "geometry", (wkt) => inBox(wkt, [0, 0, 20, 20]));

  await step("create/shapes", "POST /api/items with a polygon and a line: geography and geometry", SPATIAL, async () => {
    const statuses = [
      await create("northTenerife", "North Tenerife", { "dcterms:spatial": [value("geography", "POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))")] }),
      await create("road", "Road", { "dcterms:spatial": [value("geography", "LINESTRING(-16.32 28.48,-16.3 28.5)")] }),
      await create("planArea", "Plan, area", { "dcterms:spatial": [value("geometry", "POLYGON((1 1,9 1,9 9,1 9,1 1))")] }),
    ];
    const rows = await stored();
    return { observed: { statuses, ...rows }, ok: statuses.every((one) => one.status === 200) };
  });
  // mapbox is latitude, longitude, latitude, longitude.
  await search("geography/mapbox", "geographies inside the map box 28,-17 29,-16", { "geo[mapbox][0]": "28", "geo[mapbox][1]": "-17", "geo[mapbox][2]": "29", "geo[mapbox][3]": "-16" }, "geography", (wkt) => inBox(wkt, [-17, 28, -16, 29]));
  await search("geography/area", "geographies inside a WKT polygon", { "geo[area]": "POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))" }, "geography", (wkt) => inBox(wkt, [-17, 28, -16, 29]));
  await search("geometry/box-with-shapes", "plane geometries inside the box 0,0 20,20, a polygon among them", { "geo[box][0]": "0", "geo[box][1]": "0", "geo[box][2]": "20", "geo[box][3]": "20" }, "geometry", (wkt) => inBox(wkt, [0, 0, 20, 20]));
  await step("search/geography/around-20km-with-shapes", "The 20 km search again with a polygon and a line stored (recorded: MySQL's ST_Distance_Sphere takes points only)", SPATIAL, async () => {
    const found = await api("GET", `items?${new URLSearchParams({ ...around(20), per_page: "100" })}`);
    return { observed: { status: found.status, total: found.total, items: found.body?.map?.((one) => keyOf(one["o:id"])).sort() ?? null, error: found.body?.errors ?? found.text ?? null }, ok: null };
  });

  await eachFunction(step, site, "data_type_geography", "value", [
    "ST_AsText(value)", "ST_SRID(value)", "ST_SRID(value, 4326)", "ST_GeomFromText('POINT(-16.25 28.46)', 4326)", "ST_Centroid(value)", "ST_X(ST_Centroid(value))",
    "ST_Distance_Sphere(ST_GeomFromText('POINT(-16.2507843 28.467178)', 4326), value)", "ST_Distance(ST_GeomFromText('POINT(-16.2507843 28.467178)', 4326), value)",
    "MBRContains(ST_GeomFromText('Polygon((-17 28, -16 28, -16 29, -17 29, -17 28))', 4326), value)", "ST_Contains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))', 4326), value)",
    "ST_Contains(ST_Buffer(Point(-16.25, 28.46), 0.18), value)", "Point(-16.25, 28.46)",
  ]);
  await step("srid/after-save", "The module sets SRID 4326 on each saved geography with UPDATE … SET value = ST_SRID(value, 4326); the SRID that is stored", /ST_SRID/u, async () => {
    const rows = await site.rows("SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value)");
    const [update] = await site.sql([{ sql: "UPDATE `data_type_geography` SET `value` = ST_SRID(`value`, 4326) WHERE `resource_id` = ? AND ST_SRID(`value`) != 4326", params: [item.santaCruz] }]);
    return { observed: { srids: rows, the_update_alone: update }, expected: [[4326, rows.reduce((sum, [, count]) => sum + Number(count), 0)]], ok: rows.length === 1 && Number(rows[0][0]) === 4326 };
  });
  await step("pages/admin-item", "GET the admin pages of an item with a geography, and its edit form", SPATIAL, async () => {
    const show = await site.request(`/admin/item/${item.santaCruz}`);
    const edit = await site.request(`/admin/item/${item.santaCruz}/edit`);
    return { observed: { show: [show.status, failure(show)], edit: [edit.status, failure(edit)], shows_value: show.text.includes("POINT") }, ok: failure(show) === null && failure(edit) === null && show.text.includes("POINT") };
  });
  await step("update/api", "PATCH /api/items/<id>: the geography moves, and its row with it", SPATIAL, async () => {
    const patched = await api("PATCH", `items/${item.madrid}`, { json: { "dcterms:spatial": [value("geography", "POINT(-3.7 40.42)")] } });
    const rows = await site.rows("SELECT ST_AsText(value), ST_SRID(value) FROM data_type_geography WHERE resource_id = ?", [item.madrid]);
    return { observed: { status: patched.status, error: patched.body?.errors ?? patched.text ?? null, rows }, ok: patched.status === 200 && rows.length === 1 && rows[0][0] === asStored("POINT(-3.7 40.42)", rows[0][1]) };
  });
  await step("delete/api", "DELETE /api/items/<id>: its geometry row goes with it", SPATIAL, async () => {
    const deleted = await api("DELETE", `items/${item.planFar}`);
    const rows = await site.rows("SELECT COUNT(*) FROM data_type_geometry WHERE resource_id = ?", [item.planFar]);
    return { observed: { status: deleted.status, rows }, ok: deleted.status === 200 && isDeepStrictEqual(rows, [[0]]) };
  });

  const before = await stored();
  await site.reload();
  const after = await stored();
  opened.checks.push({ id: "reload/tables", description: "data_type_geography, data_type_geometry and the values read before the reload and after it", observed: { geography: after.geography?.length ?? null, geometry: after.geometry?.length ?? null }, ok: isDeepStrictEqual(before, after) && Array.isArray(after.geography), sql: [], failed_sql: [], exceptions: [], php_errors: [] });
  console.log(`${isDeepStrictEqual(before, after) ? "ok      " : "FAIL    "} DataTypeGeometry reload/tables`);
  await step("uninstall", "Uninstall DataTypeGeometry from the admin module page: its tables go", SPATIAL, async () => {
    const removed = await moduleAction(site, "uninstall", "DataTypeGeometry");
    const tables = await site.rows("SHOW TABLES LIKE 'data_type_geo%'");
    return { observed: { ...removed, tables }, ok: removed.state === "not installed" && tables.length === 0 };
  });
  await finish("DataTypeGeometry", opened);
}

// ---- Cartography --------------------------------------------------------------

if (given.only.includes("cartography")) {
  const opened = await open("Cartography", "carto");
  const { site, api, step } = opened;
  const SPATIAL = /data_type_geo|annotation|\bST_|\bMBR/iu;
  const ajax = { "X-Requested-With": "XMLHttpRequest" };
  const json = (response) => {
    try {
      return JSON.parse(response.text);
    } catch {
      return { unreadable: response.text.replace(/\s+/gu, " ").slice(0, 300) };
    }
  };
  const stored = async () => {
    const answers = await site.sql([
      "SELECT resource_id, property_id, ST_AsText(value), ST_SRID(value) FROM data_type_geography ORDER BY id",
      "SELECT r.id, r.resource_type FROM resource r WHERE r.resource_type LIKE '%nnotat%' ORDER BY r.id",
      "SELECT resource_id, type, value FROM value WHERE type LIKE 'geo%' ORDER BY id",
    ]);
    return answers.map((answer) => answer.rows ?? answer);
  };

  await step("install", "Install Cartography from the admin module page (Common, CustomVocab, Annotate and DataTypeGeometry are active)", SPATIAL, async () => {
    const installed = await moduleAction(site, "install", "Cartography");
    const modules = await site.rows("SELECT id, is_active, version FROM module ORDER BY id");
    return { observed: { ...installed, modules }, ok: installed.state === "active" && !installed.problem };
  });
  const siteId = (await api("GET", "sites")).body[0]["o:id"];
  const created = await api("POST", "items", { json: { "o:site": [{ "o:id": siteId }], "dcterms:title": [literal("Island map")] } });
  const itemId = created.body["o:id"];
  const annotation = {};
  const annotate = (id, description, form, expectWkt) =>
    step(id, description, SPATIAL, async () => {
      const response = await site.request("/admin/cartography/annotate", { method: "POST", headers: ajax, form });
      const answer = json(response);
      const made = answer.result?.id ?? answer.data?.id ?? answer.id ?? answer.result?.annotation?.id ?? null;
      if (made) annotation[id] = made;
      const rows = await stored();
      return { observed: { status: response.status, answer, geographies: rows[0], annotations: rows[1], values: rows[2] }, ok: response.status === 200 && Array.isArray(rows[0]) && rows[0].some(([, , wkt, srid]) => wkt === asStored(expectWkt, srid)) };
    });
  await annotate("annotate/point", "POST /admin/cartography/annotate: a point on the item's map", { resource_id: String(itemId), wkt: "POINT(-16.2518 28.4636)" }, "POINT(-16.2518 28.4636)");
  await annotate("annotate/polygon", "POST /admin/cartography/annotate: a polygon with a description", { resource_id: String(itemId), wkt: "POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))", "options[metadata][rdf:value][0]": "The north of the island" }, "POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))");

  await step("read/geometries", "GET /admin/cartography/<item>/geometries and the public one", SPATIAL, async () => {
    const admin = json(await site.request(`/admin/cartography/${itemId}/geometries`, { headers: ajax }));
    const page = await site.request(`/s/carto/cartography/${itemId}/geometries`, { headers: ajax });
    const visitor = json(page);
    const count = (answer) => (Array.isArray(answer.geometries) ? answer.geometries.length : answer.geometries ? Object.keys(answer.geometries).length : null);
    return { observed: { admin_status: admin.status ?? null, admin_geometries: count(admin), public_http: page.status, public_geometries: count(visitor), admin, visitor }, ok: count(admin) === 2 };
  });
  await step("read/api", "GET /api/annotations and the annotations of the item", SPATIAL, async () => {
    const all = await api("GET", "annotations?per_page=100");
    const ofItem = await api("GET", `annotations?resource_id=${itemId}`);
    return { observed: { status: all.status, annotations: all.body?.length ?? null, of_item: ofItem.body?.length ?? null, error: all.body?.errors ?? all.text ?? null }, ok: all.status === 200 && all.body?.length === 2 };
  });
  await step("search/annotations-in-box", "GET /api/annotations?geo[mapbox]=28,-17,29,-16 (the module writes the box longitude first: with SRID 4326 MySQL reads it latitude first and nothing is inside)", SPATIAL, async () => {
    const [[srid] = []] = await site.rows("SELECT ST_SRID(value) FROM data_type_geography LIMIT 1");
    const expected = Number(srid) === 4326 ? 0 : 2;
    const found = await api("GET", `annotations?${new URLSearchParams({ "geo[mapbox][0]": "28", "geo[mapbox][1]": "-17", "geo[mapbox][2]": "29", "geo[mapbox][3]": "-16" })}`);
    return { observed: { status: found.status, total: found.total, annotations: found.body?.length ?? null, error: found.body?.errors ?? found.text ?? null, srid: srid ?? null }, expected, ok: found.status === 200 && found.body?.length === expected };
  });
  await step("search/annotations-around", "GET /api/annotations?geo[around]… 20 km from Santa Cruz (points only on MySQL: recorded)", SPATIAL, async () => {
    const found = await api("GET", `annotations?${new URLSearchParams({ "geo[around][latitude]": "28.467178", "geo[around][longitude]": "-16.2507843", "geo[around][radius]": "20", "geo[around][unit]": "km" })}`);
    return { observed: { status: found.status, total: found.total, annotations: found.body?.length ?? null, error: found.body?.errors ?? found.text ?? null }, ok: null };
  });
  await step("update/annotation", "POST /admin/cartography/annotate with the id of the point: it moves", SPATIAL, async () => {
    const id = annotation["annotate/point"];
    if (!id) return { observed: { reason: "the point annotation was not created" }, ok: false };
    const response = await site.request("/admin/cartography/annotate", { method: "POST", headers: ajax, form: { id: String(id), wkt: "POINT(-16.25 28.47)" } });
    const rows = await stored();
    return { observed: { status: response.status, answer: json(response), geographies: rows[0] }, ok: response.status === 200 && Array.isArray(rows[0]) && rows[0].some(([, , wkt, srid]) => wkt === asStored("POINT(-16.25 28.47)", srid)) && !rows[0].some(([, , wkt, srid]) => wkt === asStored("POINT(-16.2518 28.4636)", srid)) };
  });
  for (const [id, path] of [
    ["pages/admin-item", `/admin/item/${itemId}`],
    ["pages/admin-annotations", "/admin/annotation"],
    ["pages/site-item", `/s/carto/item/${itemId}`],
  ]) {
    await step(id, `GET ${path}`, SPATIAL, async () => {
      const response = await site.request(path);
      return { observed: { status: response.status, problem: failure(response), has_cartography: /cartography/iu.test(response.text) }, ok: failure(response) === null };
    });
  }

  const before = await stored();
  await site.reload();
  const after = await stored();
  opened.checks.push({ id: "reload/tables", description: "Geographies, annotations and values read before the reload and after it", observed: { geographies: after[0]?.length ?? null, annotation_resources: after[1]?.length ?? null }, ok: isDeepStrictEqual(before, after) && Array.isArray(after[0]), sql: [], failed_sql: [], exceptions: [], php_errors: [] });
  console.log(`${isDeepStrictEqual(before, after) ? "ok      " : "FAIL    "} Cartography reload/tables`);
  await step("delete/annotation", "POST /admin/cartography/delete-annotation: the polygon and its geography go", SPATIAL, async () => {
    const id = annotation["annotate/polygon"];
    if (!id) return { observed: { reason: "the polygon annotation was not created" }, ok: false };
    const response = await site.request("/admin/cartography/delete-annotation", { method: "POST", headers: ajax, form: { id: String(id) } });
    const rows = await stored();
    return { observed: { status: response.status, answer: json(response), geographies: rows[0] }, ok: response.status === 200 && Array.isArray(rows[0]) && !rows[0].some(([, , wkt]) => /^POLYGON/u.test(wkt)) };
  });
  await step("uninstall", "Uninstall Cartography from the admin module page", SPATIAL, async () => {
    const removed = await moduleAction(site, "uninstall", "Cartography");
    return { observed: removed, ok: removed.state === "not installed" };
  });
  await finish("Cartography", opened);
}

// A run of some sections keeps what an earlier run recorded for the others.
const file = join(given.out, "mapping-workflows.json");
const earlier = existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : {};
writeJson(file, { arm: given.name, browser: `${given.browser} ${browser.version()}`, results: { ...(earlier.arm === given.name ? earlier.results : {}), ...results } });
await browser.close();
