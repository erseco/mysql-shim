import assert from "node:assert/strict";
import { once } from "node:events";
import { createServer } from "node:http";
import { gzipSync } from "node:zlib";
import { build } from "esbuild";
import { chromium, firefox, webkit } from "playwright";

export async function browserTest(target, options, files, assets) {
  const bundle = await build({
    entryPoints: ["web.mjs"], bundle: true, write: false, format: "esm", minify: true,
    external: ["worker_threads", "*.dat"],
    // Serve the selected loader and its matching WASM together, without rewriting either.
    plugins: [{
      name: "php-wasm",
      setup(build) {
        build.onResolve({ filter: /^\.\/(jspi|asyncify)\// }, ({ path }) => ({ path, external: true }));
      },
    }],
  });
  const routes = new Map([...assets,
    ["/", '<!doctype html><link rel="icon" href="data:,">'],
    ["/web.js", bundle.outputFiles[0].contents],
    ["/fixture.json", JSON.stringify(files)],
  ].map(([name, bytes]) => [name, gzipSync(bytes, { level: 9 })]));
  const server = createServer(({ url }, res) => {
    if (url === "/module.gz" && options.profile) {
      const wasm = [...routes.keys()].find(name => name.endsWith(".wasm"));
      return res.writeHead(200, { "Content-Type": "application/gzip" }).end(routes.get(wasm));
    }
    if (!routes.has(url)) return res.writeHead(404).end();
    const type = url.endsWith(".js") ? "text/javascript" : url.endsWith(".wasm") ? "application/wasm"
      : url.endsWith(".json") ? "application/json" : url.endsWith(".so") ? "application/octet-stream" : "text/html";
    res.writeHead(200, {
      "Content-Type": type, "Content-Encoding": "gzip",
      "Content-Length": routes.get(url).length, "Cache-Control": "public, max-age=600",
    }).end(routes.get(url));
  });
  const engine = { chromium, firefox, webkit, chrome: chromium }[target];
  let browser;
  try {
    server.listen(0, "127.0.0.1");
    await once(server, "listening");
    const url = `http://127.0.0.1:${server.address().port}/`;
    if (target === "safari") return await (await import("./safari.mjs")).safari(url, options);
    browser = await engine.launch(target === "chrome" ? { channel: "chrome" } : {});
    const errors = [];
    async function open() {
      const page = await browser.newPage();
      page.on("pageerror", e => errors.push(e.message));
      page.on("console", msg => { if (msg.type() === "error") errors.push(msg.text()); });
      await page.goto(url);
      return page;
    }
    const page = await open();
    const run = (page, opts) => page.evaluate(async opts => (await import("/web.js")).run(opts), opts);
    // Both concurrent runtimes must start with an empty MEMFS.
    const peer = process.env.WASM_ISOLATION === "1" ? await open() : null;
    const [first, isolated] = await Promise.all([
      run(page, options), peer && run(peer, { ...options, rounds: 0, visits: 1 }),
    ]);
    if (peer) assert.equal(isolated.visit, 1);
    await page.reload();
    const reload = await run(page, { ...options, rounds: 0, visits: 1 });
    assert.equal(reload.visit, options.visits + 1);
    assert.deepEqual(errors, []);
    return { engine: browser.version(), ...first, reload_ms: reload.startup_ms + reload.request_ms[0] };
  } finally {
    await browser?.close();
    server.close();
  }
}
