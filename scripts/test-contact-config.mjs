import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { existsSync, mkdtempSync, mkdirSync, rmSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const generator = resolve(dirname(fileURLToPath(import.meta.url)), "generate-contact-config.mjs");
const directory = mkdtempSync(join(tmpdir(), "contact-config-tests-"));
const siteKey = "production-site-key-fixture-123456";
const secretKey = "production-secret-key-fixture-123456";
let cases = 0;

function generate(overrides = {}) {
  const cwd = join(directory, String(++cases));
  mkdirSync(cwd);
  // Deliberately do not inherit developer SMTP credentials or other secrets.
  const result = spawnSync(process.execPath, [generator], {
    cwd,
    encoding: "utf8",
    env: {
      PATH: process.env.PATH,
      SITE_IN_PROGRESS: "false",
      SMTP_FORM_PASSWORD: "smtp-form-fixture",
      SMTP_INFO_PASSWORD: "smtp-info-fixture",
      TURNSTILE_SITE_KEY: siteKey,
      TURNSTILE_SECRET_KEY: secretKey,
      ...overrides,
    },
  });
  if (result.error) throw result.error;
  assert.ok(!result.stdout.includes(secretKey), "Generator must not print its Turnstile secret.");
  return { ...result, path: join(cwd, ".deploy/contact-config.php") };
}

function assertRejected(overrides, expectedMessage) {
  const result = generate(overrides);
  assert.notEqual(result.status, 0, "Unsafe production configuration must fail.");
  assert.ok(result.stderr.includes(expectedMessage), "Error must explain the invalid setting.");
  assert.ok(!existsSync(result.path), "Rejected configuration must not produce a deployable file.");
}

try {
  const valid = generate();
  assert.equal(valid.status, 0, "Production-shaped keys should generate configuration.");
  const decoded = spawnSync("php", ["-r", "echo json_encode(require $argv[1], JSON_THROW_ON_ERROR);", valid.path], {
    encoding: "utf8",
  });
  if (decoded.error) throw decoded.error;
  assert.equal(decoded.status, 0, "Generated PHP must be executable.");
  const config = JSON.parse(decoded.stdout);
  assert.equal(config.enabled, true);
  assert.deepEqual(config.turnstile, {
    secretKey,
    hostnames: ["elena-roehrborn.de", "www.elena-roehrborn.de"],
    action: "contact",
  });
  assert.equal(config.turnstile.siteKey, undefined, "Public key is not needed in private backend configuration.");
  assert.equal(statSync(valid.path).mode & 0o777, 0o600, "Private configuration must be owner-only.");

  assertRejected({ TURNSTILE_SITE_KEY: "" }, "TURNSTILE_SITE_KEY is missing");
  assertRejected({ TURNSTILE_SECRET_KEY: "" }, "TURNSTILE_SECRET_KEY is missing");
  assertRejected({ TURNSTILE_SITE_KEY: "invalid key" }, "TURNSTILE_SITE_KEY is invalid");
  assertRejected({ TURNSTILE_SECRET_KEY: "secret\nwith-newline-1234567890" }, "TURNSTILE_SECRET_KEY is invalid");

  for (const key of [
    "1x00000000000000000000AA",
    "2x00000000000000000000AB",
    "1x00000000000000000000BB",
    "2x00000000000000000000BB",
    "3x00000000000000000000FF",
  ]) {
    assertRejected({ TURNSTILE_SITE_KEY: key }, "TURNSTILE_SITE_KEY is a test key");
  }
  for (const key of [
    "1x0000000000000000000000000000000AA",
    "2x0000000000000000000000000000000AA",
    "3x0000000000000000000000000000000AA",
  ]) {
    assertRejected({ TURNSTILE_SECRET_KEY: key }, "TURNSTILE_SECRET_KEY is a test key");
  }

  const disabled = generate({ SITE_IN_PROGRESS: "true", TURNSTILE_SITE_KEY: "", TURNSTILE_SECRET_KEY: "" });
  assert.equal(disabled.status, 0, "Disabled maintenance form may be configured without Turnstile keys.");
  assertRejected({ SITE_IN_PROGRESS: "true", CONTACT_FORM_ENABLED: "true", TURNSTILE_SITE_KEY: "" }, "TURNSTILE_SITE_KEY is missing");
  assertRejected({ SITE_IN_PROGRESS: "true", TURNSTILE_SITE_KEY: "1x00000000000000000000AA" }, "TURNSTILE_SITE_KEY is a test key");
  assertRejected({ SITE_IN_PROGRESS: "true", TURNSTILE_SECRET_KEY: "1x0000000000000000000000000000000AA" }, "TURNSTILE_SECRET_KEY is a test key");
  console.log(`${cases} production contact configuration checks passed.`);
} finally {
  rmSync(directory, { recursive: true, force: true });
}
