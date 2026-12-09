<?php

declare(strict_types=1);

use TherapyWebsite\Contact\ContactDelivery;
use TherapyWebsite\Contact\ContactSubmission;
use TherapyWebsite\Contact\EmailTemplates;

/** Local development only. This class has no SMTP transport. */
final class PreviewDelivery implements ContactDelivery
{
    /** @param array<string, string> $settings */
    public function __construct(private string $directory, private array $settings)
    {
    }

    public function sendInternal(ContactSubmission $submission): void
    {
        $this->capture('internal', 'praxis@example.test', EmailTemplates::internal($submission, $this->settings));
    }

    public function sendConfirmation(ContactSubmission $submission): void
    {
        $this->capture('confirmation', $submission->email, EmailTemplates::confirmation($submission, $this->settings));
    }

    /** @param array{subject: string, html: string, text: string} $content */
    private function capture(string $kind, string $recipient, array $content): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Preview inbox is not writable.');
        }
        $id = bin2hex(random_bytes(12));
        $path = $this->directory . '/' . $id . '.json';
        $message = ['id' => $id, 'kind' => $kind, 'to' => $recipient, 'createdAt' => gmdate('c')] + $content;
        $encoded = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($path, $encoded, LOCK_EX) !== strlen($encoded)) {
            throw new RuntimeException('Preview message could not be saved.');
        }
        chmod($path, 0600);
        $files = glob($this->directory . '/*.json') ?: [];
        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
        foreach (array_slice($files, 40) as $expired) {
            unlink($expired);
        }
    }
}
