<?php

declare(strict_types=1);

// Socket-free regression driver for restricted development environments.
// This file is CLI-only, never public and never deployed.
if (PHP_SAPI !== 'cli' || getenv('CONTACT_PREVIEW_VERIFIER_FIXTURE') !== '1') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require __DIR__ . '/PreviewDelivery.php';

$request = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$directory = getenv('CONTACT_PREVIEW_STORE');
if (!is_array($request) || !is_string($directory) || !is_dir($directory)) {
    throw new RuntimeException('Invalid regression driver invocation.');
}

// ContactEndpoint reads php://input. Supply its bytes without changing the
// endpoint or adding any input/verification bypass to production code.
final class ContactTestInputStream
{
    public mixed $context = null;
    public static string $body = '';
    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return $path === 'php://input' && $mode === 'rb';
    }
    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }
    public function stream_eof(): bool { return $this->position >= strlen(self::$body); }
    public function stream_stat(): array { return []; }
}

ContactTestInputStream::$body = (string) ($request['body'] ?? '');
stream_wrapper_unregister('php');
stream_wrapper_register('php', ContactTestInputStream::class);
$_SERVER['REQUEST_METHOD'] = $request['method'] ?? 'POST';
$_SERVER['HTTP_ORIGIN'] = $request['origin'] ?? '';
$_SERVER['CONTENT_TYPE'] = $request['contentType'] ?? 'application/json';
$_SERVER['CONTENT_LENGTH'] = strlen(ContactTestInputStream::$body);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
http_response_code(200);
register_shutdown_function(static function (): void {
    fwrite(STDERR, "\n__CONTACT_TEST_STATUS__=" . http_response_code() . "\n");
});

$settings = [
    'senderName' => 'Lokale Testpraxis', 'recipientName' => 'Elena Roehrborn',
    'infoEmail' => 'praxis@example.test', 'replyWithin' => 'innerhalb von zwei Werktagen',
    'siteUrl' => 'http://127.0.0.1:4321', 'siteLabel' => 'Lokaler Formulartest',
    'practiceAddress' => 'Lokale Vorschau — keine echten E-Mails',
];
$config = $settings + [
    'enabled' => true,
    'allowedOrigins' => ['http://127.0.0.1:4321'],
    'rateLimit' => ['directory' => $directory . '/rate-limit', 'secret' => 'local-preview-only', 'maximumAttempts' => 5, 'windowSeconds' => 900],
    'turnstile' => ['secretKey' => 'local-test-fixture-only', 'hostnames' => ['example.com'], 'action' => 'contact'],
];
(new TherapyWebsite\Contact\ContactEndpoint(
    $config,
    new PreviewDelivery($directory . '/messages', $settings),
    new TherapyWebsite\Contact\TurnstileVerifier($config['turnstile'], require __DIR__ . '/test-verifier-fixture.php'),
))->handle();
