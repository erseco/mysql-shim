// Test adaptation for the host's own suites: loaded in front of Playwright's
// processes (NODE_OPTIONS=--import), it gives every browser context of a spec
// the network guard of harness.mjs, so that nothing leaves this computer. The
// specs are not changed. One line for each context in $SUITES_GUARD_LOG.
import { appendFileSync } from "node:fs";
import { createRequire } from "node:module";
import { join } from "node:path";
import { guard, refusedByProxy, refusingProxy } from "./harness.mjs";

const arm = process.cwd();
const { chromium } = createRequire(join(arm, "package.json"))("playwright-core");
const type = Object.getPrototypeOf(chromium);
const launch = type.launch;
type.launch = async function (...options) {
  const browser = await launch.apply(this, options);
  const newContext = browser.newContext.bind(browser);
  browser.newContext = async (given = {}) => {
    const context = await newContext({ ...given, proxy: await refusingProxy() });
    const network = await guard(context, process.env.PLAYWRIGHT_BASE_URL, arm, {}, this.name());
    context.on("close", () => {
      if (process.env.SUITES_GUARD_LOG) appendFileSync(process.env.SUITES_GUARD_LOG, `${JSON.stringify({ browser: this.name(), blocked: network.blocked(), served_locally: network.captured(), refused_by_proxy: refusedByProxy })}\n`);
    });
    return context;
  };
  return browser;
};
