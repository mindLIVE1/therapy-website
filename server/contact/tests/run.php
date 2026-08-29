<?php

declare(strict_types=1);

use TherapyWebsite\Contact\ContactSubmission;
use TherapyWebsite\Contact\EmailTemplates;
use TherapyWebsite\Contact\RateLimiter;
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
