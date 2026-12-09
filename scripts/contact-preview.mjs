import { spawn } from "node:child_process";
import { mkdtemp, mkdir, rm } from "node:fs/promises";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const args = process.argv.slice(2);
if (args.some((arg) => !["--reject", "--cloudflare"].includes(arg))) {
  console.error("Usage: npm run dev:contact [-- --cloudflare] [--reject]");
  process.exit(1);
}
const reject = args.includes("--reject");
const cloudflare = args.includes("--cloudflare");
const frontendPort = 4321;
const backendPort = 8787;
const children = [];
let directory;
let stopping = false;

async function ensurePortIsFree(port) {
  const server = createServer();
  await new Promise((resolvePromise, rejectPromise) => {
    server.once("error", (error) => rejectPromise(new Error(error.code === "EADDRINUSE"
      ? `Port ${port} ist bereits belegt. Bitte zuerst die laufende Vorschau beenden.`
      : `Port ${port} kann hier nicht geöffnet werden (${error.code}). Bitte den Befehl im eigenen Terminal starten, wenn diese Umgebung lokale Server einschränkt.`)));
    server.listen(port, "127.0.0.1", resolvePromise);
  });
  await new Promise((resolvePromise) => server.close(resolvePromise));
}

async function stop(code = 0) {
  if (stopping) return;
  stopping = true;
  for (const child of children) {
    if (child.exitCode === null) child.kill("SIGTERM");
  }
  await Promise.all(children.map((child) => new Promise((resolvePromise) => {
    if (child.exitCode !== null) return resolvePromise();
    const timer = setTimeout(() => { child.kill("SIGKILL"); resolvePromise(); }, 1500);
    child.once("exit", () => { clearTimeout(timer); resolvePromise(); });
  })));
  if (directory) await rm(directory, { recursive: true, force: true });
  process.exit(code);
}

function launch(command, commandArgs, env) {
  const child = spawn(command, commandArgs, { cwd: root, env, stdio: "inherit" });
  children.push(child);
  child.once("error", (error) => {
    console.error(`Could not start ${command}: ${error.message}`);
    void stop(1);
  });
  child.once("exit", (code, signal) => {
    if (!stopping) {
      console.error(`Preview process stopped (${signal ?? code}).`);
      void stop(code || 0);
    }
  });
  return child;
}

process.once("SIGINT", () => void stop());
process.once("SIGTERM", () => void stop());

try {
  await ensurePortIsFree(frontendPort);
  await ensurePortIsFree(backendPort);
  directory = await mkdtemp(join(tmpdir(), "therapy-contact-preview-"));
  await mkdir(join(directory, "empty-webroot"), { mode: 0o700 });
  const previewEnv = {
    ...process.env,
    CONTACT_PREVIEW_ENABLED: "1",
    CONTACT_PREVIEW_STORE: directory,
    CONTACT_PREVIEW_ORIGIN: `http://127.0.0.1:${frontendPort}`,
    CONTACT_PREVIEW_REJECT: reject ? "1" : "0",
    CONTACT_PREVIEW_VERIFIER_FIXTURE: cloudflare ? "0" : "1",
    CONTACT_PREVIEW_PHP_PORT: String(backendPort),
    PUBLIC_CONTACT_PREVIEW: "true",
    PUBLIC_CONTACT_PREVIEW_MODE: cloudflare ? "cloudflare" : "offline",
    PUBLIC_CONTACT_PREVIEW_REJECT: reject ? "true" : "false",
    PUBLIC_IS_DEMO: "false",
    PUBLIC_SITE_IN_PROGRESS: "false",
    PUBLIC_TURNSTILE_SITE_KEY: "1x00000000000000000000AA",
  };
  console.log("\nLokaler Formulartest — es werden KEINE E-Mails verschickt.");
  console.log(`Formular: http://127.0.0.1:${frontendPort}/kontakt`);
  console.log(`Testpostfach: http://127.0.0.1:${frontendPort}/__contact-preview`);
  if (cloudflare) {
    console.log("Modus: echte Cloudflare-Prüfschnittstelle mit öffentlichen Testschlüsseln (Internet erforderlich).");
    console.log(reject
      ? "Der offizielle Testschlüssel lehnt die serverseitige Prüfung ab."
      : "Der offizielle Testschlüssel bestätigt gültige Test-Token.");
  } else {
    console.log("Modus: Offline-Simulation des Spamschutzes — keine Verbindung zu Cloudflare.");
    console.log(reject
      ? "Die lokale Prüffunktion lehnt die Anfrage serverseitig ab."
      : "Die lokale Prüffunktion bestätigt gültige Test-Token.");
    console.log("Für den ausdrücklichen Cloudflare-Integrationstest: npm run dev:contact -- --cloudflare");
  }
  console.log("Strg+C beendet beide Server und löscht Testmails.\n");
  launch("php", ["-S", `127.0.0.1:${backendPort}`, "-t", join(directory, "empty-webroot"), join(root, "server/contact/dev/router.php")], previewEnv);
  launch(process.execPath, [join(root, "node_modules/astro/astro.js"), "dev", "--host", "127.0.0.1", "--port", String(frontendPort)], previewEnv);
} catch (error) {
  console.error(error.message);
  await stop(1);
}
