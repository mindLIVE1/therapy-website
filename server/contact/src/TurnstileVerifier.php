<?php

declare(strict_types=1);

namespace TherapyWebsite\Contact;

use Closure;
use RuntimeException;
use Throwable;

final class TurnstileVerifier
{
    private const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const MAXIMUM_RESPONSE_BYTES = 16_384;

    /**
     * @param array<string, mixed> $config The private Turnstile configuration.
     * @param null|Closure(string, array<string, string>): array{status: int, body: string} $transport
     */
    public function __construct(private array $config, private ?Closure $transport = null)
    {
    }

    public function verify(string $token): bool
    {
        if (trim($token) === '' || strlen($token) > 2_048) {
            return false;
        }

        $secret = $this->config['secretKey'] ?? null;
        $hostnames = $this->config['hostnames'] ?? null;
        if (
            !is_string($secret)
            || trim($secret) === ''
            || !is_array($hostnames)
            || $hostnames === []
            || ($this->config['action'] ?? null) !== 'contact'
        ) {
            throw new RuntimeException('Turnstile configuration is unavailable.');
        }

        foreach ($hostnames as $hostname) {
            if (!is_string($hostname) || $hostname === '' || preg_match('~^[a-z0-9.-]+$~i', $hostname) !== 1) {
                throw new RuntimeException('Turnstile hostname configuration is invalid.');
            }
        }

        // Do not forward names, messages, email addresses or visitor IP addresses.
        $parameters = ['secret' => $secret, 'response' => $token];
        try {
            $response = $this->transport !== null
                ? ($this->transport)(self::SITEVERIFY_URL, $parameters)
                : self::requestSiteverify(self::SITEVERIFY_URL, $parameters);

            if (
                !is_array($response)
                || ($response['status'] ?? null) !== 200
                || !is_string($response['body'] ?? null)
                || strlen($response['body']) > self::MAXIMUM_RESPONSE_BYTES
            ) {
                throw new RuntimeException('Turnstile response is unavailable.');
            }

            $result = json_decode($response['body'], true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new RuntimeException('Turnstile verification is unavailable.', 0, $exception);
        }

        if (!is_array($result) || !is_bool($result['success'] ?? null)) {
            throw new RuntimeException('Turnstile response is invalid.');
        }

        $errors = $result['error-codes'] ?? [];
        if (!is_array($errors)) {
            throw new RuntimeException('Turnstile response is invalid.');
        }
        foreach ($errors as $error) {
            if (!is_string($error)) {
                throw new RuntimeException('Turnstile response is invalid.');
            }
        }
        if (array_intersect(['missing-input-secret', 'invalid-input-secret', 'bad-request', 'internal-error'], $errors) !== []) {
            throw new RuntimeException('Turnstile service is unavailable.');
        }

        return $result['success'] === true
            && $errors === []
            && is_string($result['hostname'] ?? null)
            && in_array($result['hostname'], $hostnames, true)
            && ($result['action'] ?? null) === 'contact';
    }

    /**
     * @param array<string, string> $parameters
     * @return array{status: int, body: string}
     */
    public static function requestSiteverify(string $url, array $parameters): array
    {
        if ($url !== self::SITEVERIFY_URL) {
            throw new RuntimeException('Unexpected Turnstile endpoint.');
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\nConnection: close\r\n",
                'content' => http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
                'timeout' => 8,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw new RuntimeException('Turnstile connection failed.');
        }

        try {
            $body = stream_get_contents($handle, self::MAXIMUM_RESPONSE_BYTES + 1);
            $metadata = stream_get_meta_data($handle);
            if (!is_string($body) || strlen($body) > self::MAXIMUM_RESPONSE_BYTES || ($metadata['timed_out'] ?? false)) {
                throw new RuntimeException('Turnstile response could not be read.');
            }

            $headers = $metadata['wrapper_data'] ?? [];
            $status = 0;
            foreach (is_array($headers) ? $headers : [] as $header) {
                if (preg_match('~^HTTP/\S+\s+([0-9]{3})\b~i', $header, $matches) === 1) {
                    $status = (int) $matches[1];
                }
            }

            return ['status' => $status, 'body' => $body];
        } finally {
            fclose($handle);
        }
    }
}
