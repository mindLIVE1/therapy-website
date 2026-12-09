<?php

declare(strict_types=1);

namespace TherapyWebsite\Contact;

use JsonException;
use RuntimeException;

final class RateLimiter
{
    public function __construct(
        private string $directory,
        private string $secret,
        private int $maximumAttempts,
        private int $windowSeconds,
    ) {
        if ($directory === '' || $secret === '' || $maximumAttempts < 1 || $windowSeconds < 1) {
            throw new RuntimeException('Rate limit configuration is invalid.');
        }
    }

    public function allows(string $remoteAddress): bool
    {
        if (!$this->ensureDirectory()) {
            throw new RuntimeException('Rate limit directory is unavailable.');
        }

        $key = hash_hmac('sha256', $remoteAddress, $this->secret);
        $path = $this->directory . '/' . $key . '.json';
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('Rate limit file is unavailable.');
        }

        try {
            if (!@flock($handle, LOCK_EX)) {
                throw new RuntimeException('Rate limit lock is unavailable.');
            }
            if (!@chmod($path, 0600)) {
                throw new RuntimeException('Rate limit file permissions could not be secured.');
            }

            $raw = stream_get_contents($handle);
            if (!is_string($raw)) {
                throw new RuntimeException('Rate limit state could not be read.');
            }
            $stored = null;
            if ($raw !== '') {
                try {
                    $stored = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new RuntimeException('Rate limit state is invalid.', 0, $exception);
                }
                if (
                    !is_array($stored)
                    || !is_int($stored['resetAt'] ?? null)
                    || !is_int($stored['attempts'] ?? null)
                    || $stored['attempts'] < 0
                ) {
                    throw new RuntimeException('Rate limit state is invalid.');
                }
            }
            $now = time();
            $resetAt = $stored['resetAt'] ?? $now + $this->windowSeconds;
            $attempts = $stored['attempts'] ?? 0;

            if ($resetAt <= $now) {
                $attempts = 0;
                $resetAt = $now + $this->windowSeconds;
            }

            $attempts = min($attempts, $this->maximumAttempts) + 1;
            $allowed = $attempts <= $this->maximumAttempts;

            $encoded = json_encode([
                'attempts' => $attempts,
                'resetAt' => $resetAt,
            ], JSON_THROW_ON_ERROR);
            if (
                !@rewind($handle)
                || !@ftruncate($handle, 0)
                || @fwrite($handle, $encoded) !== strlen($encoded)
                || !@fflush($handle)
            ) {
                throw new RuntimeException('Rate limit state could not be stored.');
            }
            if (!@flock($handle, LOCK_UN)) {
                throw new RuntimeException('Rate limit lock could not be released.');
            }
        } finally {
            fclose($handle);
        }

        $this->removeExpiredFiles();

        return $allowed;
    }

    private function ensureDirectory(): bool
    {
        if (is_dir($this->directory)) {
            return true;
        }

        return @mkdir($this->directory, 0700, true) || is_dir($this->directory);
    }

    private function removeExpiredFiles(): void
    {
        $oldestAllowed = time() - $this->windowSeconds;
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            $modified = @filemtime($path);
            if (is_int($modified) && $modified < $oldestAllowed) {
                @unlink($path);
            }
        }
    }
}
