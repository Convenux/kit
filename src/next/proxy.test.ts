import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { NextRequest } from "next/server";

import { languageProxy } from "./proxy.ts";

const ORIGIN = "https://convenux.test";
const run = (path: string, headers: Record<string, string> = {}) =>
  languageProxy(new NextRequest(`${ORIGIN}${path}`, { headers }));
const location = (response: Response) => new URL(response.headers.get("location")!, ORIGIN);

describe("languageProxy", () => {
  it("sends /en/<path> to the bare address and keeps the query", () => {
    const to = location(run("/en/browse?x=1"));
    assert.equal(to.origin, ORIGIN);
    assert.equal(to.pathname + to.search, "/browse?x=1");
  });

  it("sends /en to the root", () => {
    const to = location(run("/en"));
    assert.equal(to.origin, ORIGIN);
    assert.equal(to.pathname, "/");
  });

  it("never redirects off-site from a doubled or backslashed slash", () => {
    for (const path of ["/en//evil.com", "/en/\\evil.com", "/en///evil.com/x?y=1", "/en/\\/evil.com"]) {
      const response = run(path);
      assert.equal(response.status, 307, path);
      assert.equal(location(response).origin, ORIGIN, path);
    }
    assert.equal(location(run("/en//evil.com")).pathname, "/evil.com");
  });

  it("redirects a reader whose browser asks for another language to /<lang>/<path>", () => {
    const to = location(run("/browse?x=1", { "accept-language": "nl" }));
    assert.equal(to.origin, ORIGIN);
    assert.equal(to.pathname + to.search, "/nl/browse?x=1");
    assert.equal(location(run("/", { "accept-language": "nl" })).pathname, "/nl");
    assert.equal(location(run("//evil.com", { "accept-language": "nl" })).origin, ORIGIN);
  });

  it("prefers the lang cookie, and rewrites English without redirecting", () => {
    assert.equal(location(run("/browse", { cookie: "lang=de", "accept-language": "nl" })).pathname, "/de/browse");
    const english = run("/browse?x=1", { "accept-language": "en" });
    assert.equal(english.headers.get("location"), null);
    assert.equal(new URL(english.headers.get("x-middleware-rewrite")!).pathname, "/en/browse");
  });

  it("lets a prefixed non-English address through", () => {
    const response = run("/nl/browse");
    assert.equal(response.headers.get("location"), null);
    assert.equal(response.headers.get("x-middleware-next"), "1");
  });
});
