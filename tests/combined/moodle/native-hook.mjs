// node --import ./native-hook.mjs <runner>: the runners and their recipes get native-lib.mjs
// where they ask for lib.mjs. native-lib.mjs itself still gets lib.mjs.
import { registerHooks } from "node:module";

registerHooks({
  resolve(specifier, context, next) {
    return next(specifier === "./lib.mjs" && /\/(core-flows|plugins|recipes)\.mjs$/.test(context.parentURL || "") ? "./native-lib.mjs" : specifier, context);
  },
});
