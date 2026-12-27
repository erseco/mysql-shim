import { loadWebRuntime } from "@php-wasm/web";
import { exercise } from "./runtime.mjs";

export async function run(options) {
  const files = await (await fetch("/fixture.json")).json();
  const saved = JSON.parse(sessionStorage.getItem("snapshot"));
  if (options.manifestUrl) options.manifestUrl = new URL("/manifest.json", location.href);
  const { data, snapshot } = await exercise(loadWebRuntime, options, files, saved);
  sessionStorage.setItem("snapshot", JSON.stringify(snapshot));
  return data;
}
