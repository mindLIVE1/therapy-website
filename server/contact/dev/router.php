<?php

declare(strict_types=1);

use TherapyWebsite\Contact\ContactEndpoint;
use TherapyWebsite\Contact\TurnstileVerifier;

// This router is never copied to the public webroot or the deployed backend.
$host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
if (PHP_SAPI !== 'cli-server'
    || getenv('CONTACT_PREVIEW_ENABLED') !== '1'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
header_remove('X-Powered-By');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

try {
    $root = dirname(__DIR__, 3);
    require $root . '/vendor/autoload.php';
    require __DIR__ . '/PreviewDelivery.php';

    $directory = getenv('CONTACT_PREVIEW_STORE');
    if (!is_string($directory) || $directory === '' || !is_dir($directory)) {
        throw new RuntimeException('Preview store is unavailable.');
    }
    $origin = getenv('CONTACT_PREVIEW_ORIGIN') ?: 'http://127.0.0.1:4321';
    $originParts = parse_url($origin);
    if (!is_array($originParts) || ($originParts['scheme'] ?? '') !== 'http'
        || !in_array($originParts['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('Preview origin is invalid.');
    }
    $origins = array_unique([$origin, str_replace('127.0.0.1', 'localhost', $origin)]);
    $messagesDirectory = $directory . '/messages';
    $rateDirectory = $directory . '/rate-limit';
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

    if ($path === '/api/contact.php') {
        $settings = [
            'senderName' => 'Elena Roehrborn Onlinetherapie — LOKALER TEST',
            'recipientName' => 'Elena Roehrborn',
            'infoEmail' => 'praxis@example.test',
            'replyWithin' => 'innerhalb von zwei Werktagen',
            'siteUrl' => $origin,
            'siteLabel' => 'Lokaler Formulartest',
            'practiceAddress' => 'Lokale Vorschau — keine echten E-Mails',
        ];
        $config = $settings + [
            'enabled' => true,
            'allowedOrigins' => $origins,
            'rateLimit' => ['directory' => $rateDirectory, 'secret' => 'local-preview-only', 'maximumAttempts' => 5, 'windowSeconds' => 900],
            'turnstile' => [
                'secretKey' => getenv('CONTACT_PREVIEW_REJECT') === '1'
                    ? '2x0000000000000000000000000000000AA'
                    : '1x0000000000000000000000000000000AA',
                'hostnames' => ['example.com'],
                'action' => 'contact',
            ],
        ];
        // Official dummy secrets omit `action`. Only this non-deployed local
        // transport supplies it after a successful real test-key response.
        $transport = static function (string $url, array $parameters): array {
            $response = TurnstileVerifier::requestSiteverify($url, $parameters);
            $body = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
            if (($body['success'] ?? false) === true && ($body['hostname'] ?? '') === 'example.com') {
                $body['action'] = 'contact';
                $response['body'] = json_encode($body, JSON_THROW_ON_ERROR);
            }
            return $response;
        };
        // The default local preview and automated tests simulate verification.
        // --cloudflare explicitly selects the real test-key request above.
        // There is no automatic fallback from a failed Cloudflare request.
        if (getenv('CONTACT_PREVIEW_VERIFIER_FIXTURE') === '1') {
            $fixture = require __DIR__ . '/test-verifier-fixture.php';
            $reject = getenv('CONTACT_PREVIEW_REJECT') === '1';
            $transport = static function (string $url, array $parameters) use ($fixture, $reject): array {
                if ($reject) {
                    return ['status' => 200, 'body' => '{"success":false,"error-codes":["invalid-input-response"]}'];
                }
                return $fixture($url, $parameters);
            };
        }
        (new ContactEndpoint(
            $config,
            new PreviewDelivery($messagesDirectory, $settings),
            new TurnstileVerifier($config['turnstile'], $transport),
        ))->handle();
    }

    if ($path === '/__contact-preview/reset' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!in_array($_SERVER['HTTP_ORIGIN'] ?? '', $origins, true)) {
            http_response_code(403);
            exit;
        }
        foreach ([$messagesDirectory, $rateDirectory] as $location) {
            foreach (glob($location . '/*.json') ?: [] as $file) {
                unlink($file);
            }
        }
        header('Location: /__contact-preview', true, 303);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        exit;
    }
    $files = glob($messagesDirectory . '/*.json') ?: [];
    usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
    $messages = [];
    foreach ($files as $file) {
        $message = json_decode((string) file_get_contents($file), true);
        if (is_array($message)) $messages[] = $message;
    }
    if ($path === '/__contact-preview/messages') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (is_string($path) && preg_match('~^/__contact-preview/mail/([a-f0-9]{24})$~D', $path, $matches)) {
        foreach ($messages as $message) {
            if (($message['id'] ?? '') === $matches[1]) {
                header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
                header('Content-Type: text/html; charset=utf-8');
                echo $message['html'];
                exit;
            }
        }
        http_response_code(404);
        exit;
    }
    if ($path !== '/__contact-preview' && $path !== '/__contact-preview/') {
        http_response_code(404);
        exit;
    }
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-src 'self'; form-action 'self'; base-uri 'none'");
    header('Content-Type: text/html; charset=utf-8');
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Lokales Testpostfach</title>
<style>body{margin:0;background:#f6f1e9;color:#322a24;font:16px/1.6 system-ui,sans-serif}main{max-width:980px;margin:auto;padding:32px 20px}h1{line-height:1.2}a{color:#3f5141}.notice{padding:18px;background:#e9ede3;border:1px solid #bbc9ad;border-radius:12px}nav{display:flex;gap:20px;align-items:center;flex-wrap:wrap;margin:24px 0}button{font:inherit;background:#3f5141;color:white;padding:10px 16px;border:0;border-radius:10px;cursor:pointer}article{padding:20px;border:1px solid #d5c9b8;border-radius:14px;background:#fffdf8;margin:24px 0}iframe{display:block;width:100%;height:650px;border:1px solid #ded5c9;border-radius:8px;background:#fffdf8}pre{white-space:pre-wrap;overflow-wrap:anywhere}dl{display:grid;grid-template-columns:110px 1fr;gap:4px 12px}dt{font-weight:600}dd{margin:0;overflow-wrap:anywhere}form{margin:0}small{font-size:14px}</style></head>
<body><main><h1>Lokales Testpostfach</h1><p class="notice"><strong>Es wurde keine E-Mail verschickt.</strong> Hier siehst du die Praxisnachricht und die Eingangsbestätigung, die eine erfolgreiche Testanfrage erzeugt. Nutze erfundene Testdaten. Die Testmails werden beim Beenden der Vorschau gelöscht.</p>
<p class="notice"><strong><?= getenv('CONTACT_PREVIEW_VERIFIER_FIXTURE') === '1' ? 'Offline-Test: Spamschutz simuliert.' : 'Cloudflare-Integrationstest mit öffentlichen Testschlüsseln.' ?></strong>
<?= getenv('CONTACT_PREVIEW_VERIFIER_FIXTURE') === '1'
    ? 'Die lokale Prüffunktion benötigt kein Internet und testet den Ablauf des Formulars. Es findet keine echte Bot-Erkennung durch Cloudflare statt.'
    : 'Das Formular verwendet die echte Cloudflare-Prüfschnittstelle. Die Testschlüssel testen die Integration, nicht die Erkennungsqualität gegen echte Bots.' ?>
<?php if (getenv('CONTACT_PREVIEW_REJECT') === '1'): ?><br><strong>Ablehnungstest aktiv:</strong> Die serverseitige Sicherheitsprüfung lehnt jede ansonsten gültige Anfrage ab.<?php endif; ?></p>
<nav><a href="/kontakt">Zum Kontaktformular</a><a href="/__contact-preview">Aktualisieren</a><form method="post" action="/__contact-preview/reset"><button type="submit">Testmails und Versandlimit zurücksetzen</button></form></nav>
<p><strong><?= count($messages) ?> Testmails</strong> · Ein erfolgreicher Formularversand erzeugt zwei Testmails. Abgewiesene Anfragen erzeugen keine.</p>
<?php if ($messages === []): ?><p>Noch keine Testmails. Sende zunächst eine normale Anfrage über das Kontaktformular und aktualisiere danach diese Seite.</p><?php endif; ?>
<?php foreach ($messages as $message): ?>
<article><h2><?= ($message['kind'] ?? '') === 'internal' ? 'Anfrage an die Praxis' : 'Eingangsbestätigung' ?></h2>
<dl><dt>An</dt><dd><?= $escape((string) ($message['to'] ?? '')) ?></dd><dt>Betreff</dt><dd><?= $escape((string) ($message['subject'] ?? '')) ?></dd><dt>Zeitpunkt</dt><dd><?= $escape((string) ($message['createdAt'] ?? '')) ?> <small>(UTC)</small></dd></dl>
<iframe sandbox title="<?= ($message['kind'] ?? '') === 'internal' ? 'Vorschau der Praxisnachricht' : 'Vorschau der Eingangsbestätigung' ?>" src="/__contact-preview/mail/<?= $escape((string) $message['id']) ?>"></iframe>
<details><summary>Textversion anzeigen</summary><pre><?= $escape((string) ($message['text'] ?? '')) ?></pre></details></article>
<?php endforeach; ?></main></body></html>
    <?php
} catch (Throwable $exception) {
    error_log('[contact-preview] request_failed: ' . $exception->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Die lokale Formularvorschau ist gerade nicht erreichbar. Bitte prüfe die Terminalausgabe.']);
}
