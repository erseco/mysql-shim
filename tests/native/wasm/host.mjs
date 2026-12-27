import assert from "node:assert/strict";
import { registerHooks } from "node:module";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";

// Keep @php-wasm/node's setup, including filesystem and process hooks. Only
// the PHP 8.3 JSPI loader and its sibling WASM binary come from this build.
export function redirectNodeHost(dir) {
  const url = pathToFileURL(resolve(dir, "php_8_3.js")).href;
  let loaded = false;
  const hooks = registerHooks({
    resolve(specifier, context, next) {
      if (/\/node-\d+-\d+\/index\.js$/.test(context.parentURL) && /\/php_\d+_\d+\.js$/.test(specifier)) {
        assert(context.parentURL.endsWith("/node-8-3/index.js"), "The control requires PHP 8.3");
        assert.equal(specifier, "./jspi/php_8_3.js");
        loaded = true;
        // The build exports an ES module outside the npm package tree.
        return { ...next(url, context), format: "module" };
      }
      return next(specifier, context);
    },
  });
  return {
    verify: () => assert(loaded, "Custom PHP 8.3 JSPI loader was not used"),
    close: () => hooks.deregister(),
  };
}
