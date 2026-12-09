<?php

declare(strict_types=1);

// Offline local preview and regression tests only. Never deployed. It exercises
// the real verifier with simulated responses without depending on the network.
return static function (string $url, array $parameters): array {
    $token = $parameters['response'] ?? '';
    if ($token === 'local-test-unavailable') {
        throw new RuntimeException('Simulated verification outage.');
    }
    $body = match ($token) {
        'local-test-valid' => ['success' => true, 'hostname' => 'example.com', 'action' => 'contact'],
        'local-test-wrong-host' => ['success' => true, 'hostname' => 'attacker.example', 'action' => 'contact'],
        'local-test-wrong-action' => ['success' => true, 'hostname' => 'example.com', 'action' => 'other'],
        default => ['success' => false, 'error-codes' => ['invalid-input-response']],
    };
    return ['status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)];
};
