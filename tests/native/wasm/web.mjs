import { loadWebRuntime } from "@php-wasm/web";
import { loadPHPRuntime } from "@php-wasm/universal";
import { exercise } from "./runtime.mjs";

// Exercise the actual Asyncify binary even on a JSPI-capable host.
// The ordinary web adapter always selects JSPI when available.
async function loadAsyncify(version, { extensions, emscriptenOptions }) {
  if (version !== "8.3" || extensions.length) throw new Error("Expected built-in modules on PHP 8.3");
  const url = new URL("/asyncify/php_8_3.js", location.href);
  return loadPHPRuntime(await import(url.href), { ...emscriptenOptions, phpWasmAsyncMode: "asyncify" });
}

export async function run(options) {
  const files = await (await fetch("/fixture.json")).json();
  const saved = JSON.parse(sessionStorage.getItem("snapshot"));
  options.manifests = options.manifests.map(path => new URL(path, location.href));
  const load = options.directAsyncify ? loadAsyncify : loadWebRuntime;
  const { data, snapshot } = await exercise(load, options, files, saved);
  if (data.phases) {
    data.phases.resources = performance.getEntriesByType("resource")
      .filter(e => e.name.startsWith(location.origin + "/"))
      .map(e => ({
        path: new URL(e.name).pathname, duration_ms: e.duration,
        encoded_bytes: e.encodedBodySize, decoded_bytes: e.decodedBodySize, transfer_bytes: e.transferSize,
      }));
  }
  sessionStorage.setItem("snapshot", JSON.stringify(snapshot));
  return data;
}
