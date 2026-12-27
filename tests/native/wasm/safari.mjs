import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { once } from "node:events";
import { createServer } from "node:net";
import { setTimeout as delay } from "node:timers/promises";

// Safari's built-in WebDriver runs in an isolated automation window. Never enable it here.
export async function safari(url, options, reloading) {
  assert.equal(process.platform, "darwin");
  const socket = createServer().listen(0, "127.0.0.1");
  await once(socket, "listening");
  const port = socket.address().port;
  socket.close();
  await once(socket, "close");
  const base = `http://127.0.0.1:${port}`;
  const driver = spawn("/usr/bin/safaridriver", ["-p", String(port)], { stdio: "inherit" });
  let session = "";
  async function send(path, payload) {
    const res = await fetch(base + session + path, {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload), signal: AbortSignal.timeout(60000),
    });
    const { value } = await res.json();
    if (!res.ok) throw new Error(value.message);
    return value;
  }
  try {
    for (let i = 0; i < 50 && driver.exitCode === null; i++) {
      if (await fetch(base + "/status").then(r => r.ok, () => false)) break;
      await delay(100);
    }
    assert.equal(driver.exitCode, null, "safaridriver unavailable");
    const { sessionId, capabilities } = await send("/session", { capabilities: { alwaysMatch: { browserName: "safari" } } });
    session = "/session/" + sessionId;
    await send("/url", { url });
    const run = async opts => {
      const result = await send("/execute/async", {
        args: [opts],
        script: `const [opts, done] = arguments;
          import("/web.js").then(m => m.run(opts)).then(done, e => done({ error: String(e) }));`,
      });
      if (result.error) throw new Error(result.error);
      return result;
    };
    const first = await run(options);
    reloading();
    await send("/refresh", {});
    const reload = await run({ ...options, rounds: 0, visits: 1 });
    assert.equal(reload.visit, options.visits + 1);
    return { engine: capabilities.browserVersion, ...first, reload_ms: reload.startup_ms + reload.request_ms[0] };
  } finally {
    try {
      if (session) await fetch(base + session, { method: "DELETE", signal: AbortSignal.timeout(5000) });
    } finally {
      if (driver.exitCode === null) driver.kill();
    }
  }
}
