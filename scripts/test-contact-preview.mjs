import assert from "node:assert/strict";
import { spawn, spawnSync } from "node:child_process";
import { mkdtemp, mkdir, readdir, readFile, rm } from "node:fs/promises";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const directory = await mkdtemp(join(tmpdir(), "therapy-contact-preview-tests-"));
await mkdir(join(directory, "empty-webroot"), { mode: 0o700 });
const origin = "http://127.0.0.1:4321";
let usingHttp = true;
const listener = createServer();
let port;
try {
  await new Promise((resolvePromise, rejectPromise) => {
    listener.once("error", rejectPromise);
    listener.listen(0, "127.0.0.1", resolvePromise);
  });
  port = listener.address().port;
  await new Promise((resolvePromise) => listener.close(resolvePromise));
} catch (error) {
  if (!["EPERM", "EACCES"].includes(error.code)) throw error;
  usingHttp = false;
  console.log("INFO Local sockets are restricted; testing the real endpoint through isolated PHP subprocesses instead.");
}
const base = `http://127.0.0.1:${port}`;
const server = usingHttp ? spawn("php", ["-S", `127.0.0.1:${port}`, "-t", join(directory, "empty-webroot"), join(root, "server/contact/dev/router.php")], {
  cwd: root,
  env: {
    ...process.env,
    CONTACT_PREVIEW_ENABLED: "1",
    CONTACT_PREVIEW_STORE: directory,
    CONTACT_PREVIEW_ORIGIN: origin,
    CONTACT_PREVIEW_VERIFIER_FIXTURE: "1",
    CONTACT_PREVIEW_REJECT: "0",
  },
  stdio: ["ignore", "ignore", "pipe"],
}) : null;
let serverLog = "";
let startupError;
server?.stderr.on("data", (chunk) => { serverLog = (serverLog + chunk).slice(-6000); });
server?.once("error", (error) => { startupError = error; });

const valid = {
  name: "Erika Mustermann",
  email: "erika@example.test",
  phone: "",
  topic: "unsicher",
  request_type: "frage",
  preferred_format: "video",
  message: "Ich möchte einen Termin vereinbaren.",
  consent: true,
  website: "",
  turnstileToken: "local-test-valid",
};

async function submit(changes = {}, extra = {}) {
  const options = {
    method: "POST",
    headers: { Origin: origin, "Content-Type": "application/json", ...extra.headers },
    body: JSON.stringify({ ...valid, ...changes }),
    signal: AbortSignal.timeout(5000),
  };
  if (usingHttp) return fetch(`${base}/api/contact.php`, options);
  const result = spawnSync("php", [join(root, "server/contact/dev/endpoint-cli.php")], {
    cwd: root, encoding: "utf8", timeout: 5000,
    input: JSON.stringify({ body: options.body, method: options.method, origin: options.headers.Origin }),
    env: { ...process.env, CONTACT_PREVIEW_STORE: directory, CONTACT_PREVIEW_VERIFIER_FIXTURE: "1" },
  });
  if (result.error) throw result.error;
  const status = Number(result.stderr.match(/__CONTACT_TEST_STATUS__=(\d+)/)?.[1]);
  assert.ok(status >= 200 && status <= 599, `No response status from CLI driver: ${result.stderr}`);
  return new Response(result.stdout, { status });
}
async function messages() {
  if (!usingHttp) {
    const files = await readdir(join(directory, "messages")).catch(() => []);
    return Promise.all(files.filter((file) => file.endsWith(".json")).map(async (file) => JSON.parse(await readFile(join(directory, "messages", file), "utf8"))));
  }
  return (await fetch(`${base}/__contact-preview/messages`)).json();
}
async function reset() {
  if (!usingHttp) {
    await rm(join(directory, "messages"), { recursive: true, force: true });
    await rm(join(directory, "rate-limit"), { recursive: true, force: true });
    return;
  }
  const response = await fetch(`${base}/__contact-preview/reset`, {
    method: "POST", headers: { Origin: origin }, redirect: "manual",
  });
  assert.equal(response.status, 303);
}
let passed = 0;
async function test(name, callback) {
  await reset();
  await callback();
  passed++;
  console.log(`PASS ${usingHttp ? "HTTP" : "ENDPOINT"} ${name}`);
}

try {
  let ready = !usingHttp;
  for (let attempt = 0; usingHttp && attempt < 50; attempt++) {
    if (startupError) throw startupError;
    if (server.exitCode !== null) throw new Error("PHP server exited during startup.");
    try {
      const response = await fetch(`${base}/__contact-preview/messages`, { signal: AbortSignal.timeout(250) });
      if (response.status === 200) { ready = true; break; }
    } catch { /* Wait briefly for the local server. */ }
    await new Promise((resolvePromise) => setTimeout(resolvePromise, 100));
  }
  assert.ok(ready, "PHP preview server did not become ready.");

  await test("valid request captures both mails without SMTP", async () => {
    const response = await submit();
    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), { success: true, confirmationSent: true });
    const captured = await messages();
    assert.equal(captured.length, 2);
    assert.deepEqual(captured.map((mail) => mail.kind).sort(), ["confirmation", "internal"]);
    assert.ok(captured.find((mail) => mail.kind === "internal").text.includes(valid.message));
    assert.ok(!captured.find((mail) => mail.kind === "confirmation").text.includes(valid.message));
  });
  await test("screenshot-style URL in name is rejected before either mail", async () => {
    const response = await submit({ name: "https://spam.example.net", message: "Claim your spot at https://spam.example.net" });
    assert.equal(response.status, 422);
    assert.ok((await response.json()).errors.name);
    assert.equal((await messages()).length, 0);
  });
  await test("international names and legitimate message links remain valid", async () => {
    const response = await submit({ name: "Dr. Zoë O’Connor-Öztürk", message: "Meine Rückfrage betrifft https://example.org/information." });
    assert.equal(response.status, 200);
    assert.equal((await messages()).length, 2);
  });
  for (const [label, token] of [
    ["missing token", ""], ["forged token", "forged-token"],
    ["wrong hostname", "local-test-wrong-host"], ["wrong action", "local-test-wrong-action"],
  ]) {
    await test(`${label} never generates email`, async () => {
      const response = await submit({ turnstileToken: token });
      assert.equal(response.status, 422);
      assert.ok((await response.json()).errors.turnstileToken);
      assert.equal((await messages()).length, 0);
    });
  }
  await test("verification outage fails closed", async () => {
    const response = await submit({ turnstileToken: "local-test-unavailable" });
    assert.equal(response.status, 503);
    assert.equal((await messages()).length, 0);
  });
  await test("honeypot silently discards bot requests", async () => {
    const response = await submit({ website: "filled-by-bot", turnstileToken: "" });
    assert.equal(response.status, 200);
    assert.equal((await messages()).length, 0);
  });
  await test("rate limit blocks the sixth attempt", async () => {
    for (let count = 0; count < 5; count++) {
      assert.equal((await submit({ turnstileToken: "" })).status, 422);
    }
    const response = await submit();
    assert.equal(response.status, 429);
    if (usingHttp) assert.equal(response.headers.get("retry-after"), "900");
    assert.equal((await messages()).length, 0);
  });
  await test("foreign Origin is rejected", async () => {
    const response = await submit({}, { headers: { Origin: "https://attacker.example" } });
    assert.equal(response.status, 403);
    assert.equal((await messages()).length, 0);
  });
  if (usingHttp) await test("preview does not expose backend source files", async () => {
    const response = await fetch(`${base}/server/contact/dev/router.php`);
    assert.equal(response.status, 404);
    const inbox = await fetch(`${base}/__contact-preview`);
    assert.ok((await inbox.text()).includes("Es wurde keine E-Mail verschickt"));
  });
  console.log(`${passed} ${usingHttp ? "HTTP" : "endpoint"} contact tests passed (deterministic local verifier; no network or email).`);
  if (!usingHttp) console.log("INFO Browser preview/router HTTP exposure still needs a local terminal test; sockets are unavailable here.");
} catch (error) {
  console.error(error);
  console.error(serverLog);
  process.exitCode = 1;
} finally {
  if (server && server.exitCode === null) {
    server.kill("SIGTERM");
    await new Promise((resolvePromise) => {
      const timer = setTimeout(() => { server.kill("SIGKILL"); resolvePromise(); }, 1500);
      server.once("exit", () => { clearTimeout(timer); resolvePromise(); });
    });
  }
  await rm(directory, { recursive: true, force: true });
}
