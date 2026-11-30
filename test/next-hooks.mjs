// Lets `node --test` load `next/server`, which the next package declares no exports for:
// the bare specifier is the file of that name. Tests only; the shipped code is untouched.
import { registerHooks } from "node:module";

registerHooks({
  resolve(specifier, context, next) {
    return next(specifier === "next/server" ? "next/server.js" : specifier, context);
  },
});
