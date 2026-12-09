import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { setImmediate as nextTick } from "node:timers/promises";
import vm from "node:vm";
import { transformWithEsbuild } from "vite";

const sourcePath = new URL("../src/scripts/turnstile.ts", import.meta.url);
const { code } = await transformWithEsbuild(await readFile(sourcePath, "utf8"), sourcePath.pathname, {
  loader: "ts",
  format: "cjs",
  target: "es2022",
});

// Exercise the real compiled client against the documented browser/Turnstile
// interfaces. No network request, browser installation or real timer is needed.
function browser() {
  const scripts = [];
  const timers = new Map();
  const state = { options: undefined, renders: 0, executions: 0, resets: 0, throwOnExecute: false };
  let nextTimer = 0;
  const api = {
    // Real Turnstile explicitly throws when ready() is used with async/defer.
    // Reproduce that contract so this loader regression cannot pass silently.
    ready() { throw new Error("Remove async/defer before using turnstile.ready()"); },
    render(_container, options) {
      state.options = options;
      state.renders++;
      return "contact-widget";
    },
    execute(id) {
      assert.equal(id, "contact-widget");
      state.executions++;
      if (state.throwOnExecute) throw new Error("Unavailable challenge");
    },
    reset(id) {
      assert.equal(id, "contact-widget");
      state.resets++;
    },
  };
  const window = {
    setTimeout(callback, delay) {
      const id = ++nextTimer;
      timers.set(id, { callback, delay });
      return id;
    },
    clearTimeout(id) { timers.delete(id); },
    matchMedia() { return { matches: false }; },
  };
  const module = { exports: {} };
  vm.runInNewContext(code, {
    module,
    exports: module.exports,
    window,
    document: {
      createElement(tag) {
        assert.equal(tag, "script");
        return { removed: false, remove() { this.removed = true; } };
      },
      head: { append(script) { scripts.push(script); } },
    },
  }, { filename: sourcePath.pathname });
  const container = { scrollIntoView() {} };
  return {
    scripts, timers, state,
    protection: (sitekey = "public-sitekey", element = container) => module.exports.contactProtection(element, sitekey),
    async load() {
      assert.ok(scripts.length > 0, "A script must have been requested.");
      const script = scripts.at(-1);
      assert.equal(script.src, "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit");
      window.turnstile = api;
      script.onload();
      await nextTick();
    },
    fireTimer(delay) {
      const entry = [...timers.entries()].find(([, timer]) => timer.delay === delay);
      assert.ok(entry, `Expected a ${delay}ms timer.`);
      timers.delete(entry[0]);
      entry[1].callback();
    },
    respond(token) { state.options.callback(token); },
  };
}

const tests = [];
function test(name, run) { tests.push({ name, run }); }

test("construction is lazy and every submission awaits a fresh token", async () => {
  const page = browser();
  const protection = page.protection();
  assert.equal(page.scripts.length, 0, "Constructing protection must not load third-party code.");
  assert.equal(page.timers.size, 0);

  const first = protection.token();
  assert.equal(page.scripts.length, 1);
  assert.equal(page.state.executions, 0, "Must await API readiness.");
  await page.load();
  assert.equal(page.state.options.action, "contact");
  assert.equal(page.state.options.execution, "execute");
  assert.equal(page.state.executions, 1);
  page.respond("first-single-use-token");
  assert.equal(await first, "first-single-use-token");
  protection.reset();

  let secondSettled = false;
  const second = protection.token().then((token) => { secondSettled = true; return token; });
  await nextTick();
  assert.equal(secondSettled, false, "A consumed token must never be reused.");
  assert.equal(page.state.executions, 2);
  assert.equal(page.state.renders, 1);
  assert.ok(page.state.resets >= 1);
  assert.equal(page.scripts.length, 1, "A ready API must be reused.");
  page.respond("second-single-use-token");
  assert.equal(await second, "second-single-use-token");
  protection.reset();
  assert.equal(page.timers.size, 0);
});

test("missing site key or container blocks without loading external code", async () => {
  const page = browser();
  await assert.rejects(page.protection("").token(), /vorübergehend nicht verfügbar/);
  await assert.rejects(page.protection("public-sitekey", null).token(), /vorübergehend nicht verfügbar/);
  assert.equal(page.scripts.length, 0);
  assert.equal(page.state.executions, 0);
});

for (const [callback, message] of [
  ["error-callback", /fehlgeschlagen/],
  ["expired-callback", /abgelaufen/],
  ["timeout-callback", /zu lange gedauert/],
  ["unsupported-callback", /nicht unterstützt/],
]) {
  test(`${callback} rejects and a later submission recovers`, async () => {
    const page = browser();
    const protection = page.protection();
    const pending = protection.token();
    await page.load();
    const rejected = assert.rejects(pending, message);
    page.state.options[callback]();
    await rejected;
    assert.equal(page.timers.size, 0);
    protection.reset();

    const retry = protection.token();
    await nextTick();
    page.respond("valid-retry-token");
    assert.equal(await retry, "valid-retry-token");
    protection.reset();
  });
}

for (const failure of ["script-error", "script-timeout"]) {
  test(`${failure} rejects and allows loading the API again`, async () => {
    const page = browser();
    const protection = page.protection();
    const rejected = assert.rejects(protection.token(), /nicht geladen/);
    if (failure === "script-error") page.scripts[0].onerror();
    else page.fireTimer(15_000);
    await rejected;
    assert.equal(page.scripts[0].removed, true);
    assert.equal(page.timers.size, 0);

    const retry = protection.token();
    assert.equal(page.scripts.length, 2);
    await page.load();
    page.respond("retry-after-loading-failure");
    assert.equal(await retry, "retry-after-loading-failure");
    protection.reset();
  });
}

test("challenge watchdog rejects a hanging check and permits retry", async () => {
  const page = browser();
  const protection = page.protection();
  const pending = protection.token();
  await page.load();
  const rejected = assert.rejects(pending, /zu lange gedauert/);
  page.fireTimer(120_000);
  await rejected;
  protection.reset();
  const retry = protection.token();
  await nextTick();
  page.respond("retry-after-watchdog");
  assert.equal(await retry, "retry-after-watchdog");
  protection.reset();
});

test("reset cancels a pending check and a later submission succeeds", async () => {
  const page = browser();
  const protection = page.protection();
  const pending = protection.token();
  await page.load();
  const rejected = assert.rejects(pending, /fehlgeschlagen/);
  protection.reset();
  await rejected;
  assert.equal(page.timers.size, 0);
  const retry = protection.token();
  await nextTick();
  page.respond("retry-after-reset");
  assert.equal(await retry, "retry-after-reset");
  protection.reset();
});

test("execution exceptions reject instead of hanging and allow recovery", async () => {
  const page = browser();
  const protection = page.protection();
  page.state.throwOnExecute = true;
  const rejected = assert.rejects(protection.token(), /fehlgeschlagen/);
  await page.load();
  await rejected;
  assert.equal(page.timers.size, 0);
  protection.reset();
  page.state.throwOnExecute = false;
  const retry = protection.token();
  await nextTick();
  page.respond("retry-after-execution-error");
  assert.equal(await retry, "retry-after-execution-error");
  protection.reset();
});

for (const { name, run } of tests) {
  await run();
  console.log(`PASS ${name}`);
}
console.log(`${tests.length} frontend contact protection checks passed.`);
