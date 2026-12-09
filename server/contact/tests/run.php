<?php

declare(strict_types=1);

use TherapyWebsite\Contact\ContactSubmission;
use TherapyWebsite\Contact\EmailTemplates;
use TherapyWebsite\Contact\RateLimiter;
use TherapyWebsite\Contact\TurnstileVerifier;
use TherapyWebsite\Contact\ValidationException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$tests = [];

$tests['valid submission is normalized'] = static function (): void {
    $submission = ContactSubmission::fromPayload([
        'name' => '  Erika Mustermann  ',
        'email' => 'ERIKA@example.com',
        'phone' => '',
        'topic' => 'paartherapie',
        'request_type' => 'kennenlernen',
        'preferred_format' => 'video',
        'message' => " Kurze Nachricht.\r\nDanke. ",
        'consent' => true,
    ]);

    assertSame('Erika Mustermann', $submission->name);
    assertSame('ERIKA@example.com', $submission->email);
    assertSame('Paartherapie', $submission->topicLabel());
    assertSame('kennenlernen', $submission->requestType);
    assertSame('video', $submission->preferredFormat);
    assertSame('Kostenloses Kennenlerngespräch (15 Min.)', $submission->requestTypeLabel());
    assertSame('Per Video (online)', $submission->preferredFormatLabel());
    assertSame("Kurze Nachricht.\nDanke.", $submission->message);
};

$tests['optional values may be empty'] = static function (): void {
    $submission = ContactSubmission::fromPayload([
        'name' => 'Erika Mustermann',
        'email' => 'erika@example.com',
        'phone' => '',
        'topic' => 'unsicher',
        'message' => '',
        'consent' => true,
    ]);

    assertSame('', $submission->phone);
    assertSame('', $submission->message);
    assertSame('kennenlernen', $submission->requestType);
    assertSame('video', $submission->preferredFormat);
};

$tests['phone is optional even when phone format is selected'] = static function (): void {
    $submission = ContactSubmission::fromPayload([
        'name' => 'Erika Mustermann',
        'email' => 'erika@example.com',
        'phone' => '',
        'topic' => 'einzeltherapie',
        'request_type' => 'kennenlernen',
        'preferred_format' => 'telefon',
        'consent' => true,
    ]);
    assertTrue($submission->preferredFormat === 'telefon');
    assertTrue($submission->phone === '');
};

$tests['invalid values are rejected'] = static function (): void {
    try {
        ContactSubmission::fromPayload([
            'name' => '',
            'email' => 'not-an-email',
            'topic' => 'invalid',
            'request_type' => 'unknown',
            'preferred_format' => 'smoke-signal',
            'consent' => false,
        ]);
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
        assertTrue(isset($errors['name'], $errors['email'], $errors['topic'], $errors['request_type'], $errors['preferred_format'], $errors['consent']));
        return;
    }

    throw new RuntimeException('Expected validation to fail.');
};

$tests['links and bare domains are rejected as names'] = static function (): void {
    foreach ([
        'https://spam.example/offer',
        'HTTP://spam.example',
        'Erika www.spam.example',
        'spam.example',
        'sub.spam.example/offer?deal=1',
        'angebot.de',
        'münchen.de',
        'xn--mnchen-3ya.de',
    ] as $name) {
        try {
            ContactSubmission::fromPayload(validPayload(['name' => $name]));
        } catch (ValidationException $exception) {
            assertTrue(isset($exception->errors()['name']));
            continue;
        }
        throw new RuntimeException('Expected a link in the name field to be rejected.');
    }
};

$tests['international names and message links remain valid'] = static function (): void {
    foreach (["Anne-Marie O'Connor", 'J. R. Müller', 'J.R. Müller', 'D’Arcy', '王小明', 'Мария Иванова', 'د. فاطمة'] as $name) {
        $submission = ContactSubmission::fromPayload(validPayload([
            'name' => $name,
            'message' => 'Mein Anliegen: https://example.com und www.example.org.',
        ]));
        assertSame($name, $submission->name);
        assertSame('Mein Anliegen: https://example.com und www.example.org.', $submission->message);
    }
};

$tests['email templates escape content and keep confirmation neutral'] = static function (): void {
    $submission = ContactSubmission::fromPayload([
        'name' => '<Erika>',
        'email' => 'erika@example.com',
        'phone' => '',
        'topic' => 'sexualtherapie',
        'request_type' => 'kennenlernen',
        'preferred_format' => 'video',
        'message' => '<script>alert(1)</script>',
        'consent' => true,
    ]);

    $settings = [
        'senderName' => 'Testpraxis',
        'recipientName' => 'Elena Roehrborn',
        'infoEmail' => 'praxis@example.test',
        'replyWithin' => 'innerhalb von zwei Werktagen',
        'siteUrl' => 'https://example.test',
        'siteLabel' => 'example.test',
        'practiceAddress' => 'Teststraße 1, 12345 Teststadt',
    ];
    $internal = EmailTemplates::internal($submission, $settings);
    $confirmation = EmailTemplates::confirmation($submission, $settings);

    assertTrue(str_contains($internal['html'], '&lt;script&gt;'));
    assertTrue(!str_contains($internal['html'], '<script>'));
    assertTrue(str_contains($internal['html'], 'Kostenloses Kennenlerngespr&auml;ch (15 Min.)') || str_contains($internal['html'], 'Kostenloses Kennenlerngespräch (15 Min.)'));
    assertTrue(str_contains($internal['subject'], '[Kennenlerngespräch - Per Video (online)]'));
    assertTrue(!str_contains($confirmation['html'], 'Sexualtherapie'));
    assertTrue(!str_contains($confirmation['html'], 'alert(1)'));
    assertTrue(str_contains($confirmation['text'], 'innerhalb von zwei Werktagen'));
    assertTrue(str_contains($confirmation['text'], 'kostenloses 15-minütiges Kennenlerngespräch'));
    assertSame('Vielen Dank für Ihre Nachricht', $confirmation['subject']);
    assertTrue(str_contains($confirmation['html'], 'Vielen Dank für Ihr Vertrauen'));
    assertTrue(str_contains($confirmation['html'], 'Liebe Grüße,<br>Elena Roehrborn'));
    assertTrue(str_contains($confirmation['text'], "Liebe Grüße,\nElena Roehrborn"));
    assertTrue(str_contains($confirmation['html'], 'praxis@example.test'));
    assertTrue(str_contains($confirmation['text'], 'Testpraxis'));
};

$tests['rate limiter blocks after configured threshold'] = static function (): void {
    $directory = sys_get_temp_dir() . '/contact-test-' . bin2hex(random_bytes(5));
    $limiter = new RateLimiter($directory, 'test-secret', 2, 60);

    assertTrue($limiter->allows('192.0.2.1'));
    assertTrue($limiter->allows('192.0.2.1'));
    assertTrue(!$limiter->allows('192.0.2.1'));

    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
};

$tests['rate limiter does not mix different IP addresses'] = static function (): void {
    $directory = sys_get_temp_dir() . '/contact-test-' . bin2hex(random_bytes(5));
    try {
        $limiter = new RateLimiter($directory, 'test-secret', 1, 60);
        assertTrue($limiter->allows('192.0.2.1'));
        assertTrue(!$limiter->allows('192.0.2.1'));
        assertTrue($limiter->allows('192.0.2.2'));
    } finally {
        removeTestDirectory($directory);
    }
};

$tests['rate limiter resets an expired window'] = static function (): void {
    $directory = sys_get_temp_dir() . '/contact-test-' . bin2hex(random_bytes(5));
    try {
        $limiter = new RateLimiter($directory, 'test-secret', 1, 60);
        assertTrue($limiter->allows('192.0.2.1'));
        $path = $directory . '/' . hash_hmac('sha256', '192.0.2.1', 'test-secret') . '.json';
        file_put_contents($path, json_encode(['attempts' => 1, 'resetAt' => time() - 1]));
        assertTrue($limiter->allows('192.0.2.1'));
        assertTrue(!$limiter->allows('192.0.2.1'));
    } finally {
        removeTestDirectory($directory);
    }
};

$tests['rate limiter fails closed when storage is unavailable or corrupt'] = static function (): void {
    $directory = sys_get_temp_dir() . '/contact-test-' . bin2hex(random_bytes(5));
    file_put_contents($directory, 'not a directory');
    try {
        assertThrowsRuntime(static fn () => (new RateLimiter($directory, 'test-secret', 2, 60))->allows('192.0.2.1'));
    } finally {
        unlink($directory);
    }

    mkdir($directory);
    $path = $directory . '/' . hash_hmac('sha256', '192.0.2.1', 'test-secret') . '.json';
    try {
        mkdir($path);
        assertThrowsRuntime(static fn () => (new RateLimiter($directory, 'test-secret', 2, 60))->allows('192.0.2.1'));
        rmdir($path);
        file_put_contents($path, '{broken');
        assertThrowsRuntime(static fn () => (new RateLimiter($directory, 'test-secret', 2, 60))->allows('192.0.2.1'));
    } finally {
        removeTestDirectory($directory);
    }
};

$tests['rate limiter fails closed on lock and write failures'] = static function (): void {
    stream_wrapper_register('contact-test-storage', FailingRateLimitStorage::class);
    try {
        foreach (['lock', 'truncate', 'write', 'flush'] as $failure) {
            FailingRateLimitStorage::$failure = $failure;
            $limiter = new RateLimiter('contact-test-storage://directory', 'test-secret', 2, 60);
            assertThrowsRuntime(static fn () => $limiter->allows('192.0.2.1'));
        }
    } finally {
        stream_wrapper_unregister('contact-test-storage');
    }
};

$tests['Turnstile rejects empty and oversized tokens without contacting the provider'] = static function (): void {
    $verifier = new TurnstileVerifier(turnstileConfig(), static function (): array {
        throw new LogicException('Provider must not be called for malformed tokens.');
    });
    assertTrue(!$verifier->verify(''));
    assertTrue(!$verifier->verify('   '));
    assertTrue(!$verifier->verify(str_repeat('x', 2_049)));
};

$tests['Turnstile accepts only verified hostname and contact action and sends no personal details'] = static function (): void {
    $requests = [];
    $verifier = new TurnstileVerifier(turnstileConfig(), static function (string $url, array $parameters) use (&$requests): array {
        $requests[] = [$url, $parameters];
        return siteverifyResponse(['success' => true, 'hostname' => 'example.test', 'action' => 'contact']);
    });
    assertTrue($verifier->verify(str_repeat('x', 2_048)));
    assertSame([[
        'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ['secret' => 'unit-test-secret', 'response' => str_repeat('x', 2_048)],
    ]], $requests);
};

$tests['Turnstile rejects invalid or replayed tokens and wrong hostname or action'] = static function (): void {
    foreach ([
        ['success' => false, 'error-codes' => ['invalid-input-response']],
        ['success' => false, 'error-codes' => ['timeout-or-duplicate']],
        ['success' => true, 'hostname' => 'attacker.example', 'action' => 'contact'],
        ['success' => true, 'hostname' => 'example.test.attacker.example', 'action' => 'contact'],
        ['success' => true, 'hostname' => 'example.test', 'action' => 'login'],
        ['success' => true, 'hostname' => 'example.test'],
        ['success' => true, 'action' => 'contact'],
        ['success' => true, 'hostname' => 'example.test', 'action' => 'contact', 'error-codes' => ['invalid-input-response']],
    ] as $result) {
        $verifier = new TurnstileVerifier(turnstileConfig(), static fn (): array => siteverifyResponse($result));
        assertTrue(!$verifier->verify('candidate-token'));
    }
};

$tests['Turnstile fails closed for missing or invalid configuration'] = static function (): void {
    foreach ([
        [],
        array_replace(turnstileConfig(), ['secretKey' => '']),
        array_replace(turnstileConfig(), ['hostnames' => []]),
        array_replace(turnstileConfig(), ['hostnames' => ['https://example.test']]),
        array_replace(turnstileConfig(), ['action' => 'login']),
    ] as $config) {
        $called = false;
        $verifier = new TurnstileVerifier($config, static function () use (&$called): array {
            $called = true;
            return siteverifyResponse(['success' => true, 'hostname' => 'example.test', 'action' => 'contact']);
        });
        assertThrowsRuntime(static fn () => $verifier->verify('candidate-token'));
        assertTrue(!$called);
    }
};

$tests['Turnstile fails closed for provider outages and malformed responses'] = static function (): void {
    $transports = [
        static function (): array { throw new RuntimeException('Connection timed out.'); },
        static fn (): array => ['status' => 503, 'body' => '{}'],
        static fn (): array => ['status' => 302, 'body' => '{}'],
        static fn (): array => ['status' => 200, 'body' => '{broken'],
        static fn (): array => ['status' => 200, 'body' => str_repeat('x', 16_385)],
        static fn (): array => siteverifyResponse(['success' => 'true']),
        static fn (): array => siteverifyResponse(['success' => false, 'error-codes' => [['unexpected']]]),
    ];
    foreach (['missing-input-secret', 'invalid-input-secret', 'bad-request', 'internal-error'] as $code) {
        $transports[] = static fn (): array => siteverifyResponse(['success' => false, 'error-codes' => [$code]]);
    }
    foreach ($transports as $transport) {
        $verifier = new TurnstileVerifier(turnstileConfig(), $transport);
        assertThrowsRuntime(static fn () => $verifier->verify('candidate-token'));
    }
};

/** @param array<string, mixed> $overrides */
function validPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Erika Mustermann',
        'email' => 'erika@example.test',
        'topic' => 'unsicher',
        'consent' => true,
    ], $overrides);
}

function turnstileConfig(): array
{
    return ['secretKey' => 'unit-test-secret', 'hostnames' => ['example.test', 'www.example.test'], 'action' => 'contact'];
}

function siteverifyResponse(array $result): array
{
    return ['status' => 200, 'body' => json_encode($result, JSON_THROW_ON_ERROR)];
}

function assertThrowsRuntime(Closure $operation): void
{
    try {
        $operation();
    } catch (RuntimeException $exception) {
        return;
    }
    throw new RuntimeException('Expected operation to fail closed.');
}

function removeTestDirectory(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}

/** Simulates filesystem failures without depending on OS or user permissions. */
final class FailingRateLimitStorage
{
    /** @var resource|null */
    public $context;

    public static string $failure = 'lock';

    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0040700];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return self::$failure !== 'lock';
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        return ['mode' => 0100600, 'size' => 0];
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_truncate(int $newSize): bool
    {
        return self::$failure !== 'truncate';
    }

    public function stream_write(string $data): int
    {
        return self::$failure === 'write' ? 0 : strlen($data);
    }

    public function stream_flush(): bool
    {
        return self::$failure !== 'flush';
    }
}

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Assertion failed: values are not identical.');
    }
}

function assertTrue(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: condition is false.');
    }
}

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS {$name}\n";
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDERR, "FAIL {$name}: {$exception->getMessage()}\n");
    }
}

if ($failures > 0) {
    exit(1);
}

echo count($tests) . " tests passed.\n";
