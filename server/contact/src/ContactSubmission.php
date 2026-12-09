<?php

declare(strict_types=1);

namespace TherapyWebsite\Contact;

final class ContactSubmission
{
    /** @var array<string, string> */
    private const REQUEST_TYPES = [
        'kennenlernen' => 'Kostenloses Kennenlerngespräch (15 Min.)',
        'therapie' => 'Reguläre Therapiesitzung',
        'frage' => 'Allgemeine Nachricht / Frage',
    ];

    /** @var array<string, string> */
    private const FORMATS = [
        'video' => 'Per Video (online)',
        'telefon' => 'Per Telefon (online)',
    ];

    /** @var array<string, string> */
    private const TOPICS = [
        'einzeltherapie' => 'Einzeltherapie',
        'paartherapie' => 'Paartherapie',
        'sexualtherapie' => 'Sexualtherapie',
        'unsicher' => 'Noch nicht sicher',
    ];

    public function __construct(
        public string $name,
        public string $email,
        public string $phone,
        public string $topic,
        public string $message,
        public string $requestType = 'kennenlernen',
        public string $preferredFormat = 'video',
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $name = self::text($payload, 'name');
        $email = self::text($payload, 'email');
        $phone = self::text($payload, 'phone');
        $topic = self::text($payload, 'topic');
        $message = self::text($payload, 'message', true);
        $requestType = self::text($payload, 'request_type');
        if ($requestType === '') {
            $requestType = 'kennenlernen';
        }
        $preferredFormat = self::text($payload, 'preferred_format');
        if ($preferredFormat === '') {
            $preferredFormat = 'video';
        }

        $errors = [];

        if (
            $name === ''
            || self::length($name) > 120
            || self::hasHeaderBreak($name)
            || self::containsNameLink($name)
        ) {
            $errors['name'] = 'Bitte geben Sie einen gültigen Namen ein.';
        }

        if (
            $email === ''
            || self::length($email) > 254
            || self::hasHeaderBreak($email)
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            $errors['email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
        }

        if (!array_key_exists($requestType, self::REQUEST_TYPES)) {
            $errors['request_type'] = 'Bitte wählen Sie eine gültige Anfrageart aus.';
        }

        if (!array_key_exists($preferredFormat, self::FORMATS)) {
            $errors['preferred_format'] = 'Bitte wählen Sie ein gültiges Gesprächsformat aus.';
        }

        if ($phone !== '' && (self::length($phone) > 50 || self::hasHeaderBreak($phone))) {
            $errors['phone'] = 'Bitte prüfen Sie die Telefonnummer.';
        }

        if (!array_key_exists($topic, self::TOPICS)) {
            $errors['topic'] = 'Bitte wählen Sie ein Angebot aus.';
        }

        if (self::length($message) > 2_000) {
            $errors['message'] = 'Die Nachricht darf höchstens 2.000 Zeichen lang sein.';
        }

        if (($payload['consent'] ?? null) !== true) {
            $errors['consent'] = 'Bitte bestätigen Sie die Datenschutzeinwilligung.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new self($name, $email, $phone, $topic, $message, $requestType, $preferredFormat);
    }

    public function topicLabel(): string
    {
        return self::TOPICS[$this->topic];
    }

    public function requestTypeLabel(): string
    {
        return self::REQUEST_TYPES[$this->requestType] ?? $this->requestType;
    }

    public function preferredFormatLabel(): string
    {
        return self::FORMATS[$this->preferredFormat] ?? $this->preferredFormat;
    }

    /** @param array<string, mixed> $payload */
    private static function text(array $payload, string $key, bool $multiline = false): string
    {
        $value = $payload[$key] ?? '';
        if (!is_string($value)) {
            return '';
        }

        $value = str_replace("\0", '', $value);
        if ($multiline) {
            $value = preg_replace("/\r\n?|\n/", "\n", $value) ?? $value;
        }

        return trim($value);
    }

    private static function hasHeaderBreak(string $value): bool
    {
        return str_contains($value, "\r") || str_contains($value, "\n");
    }

    private static function containsNameLink(string $name): bool
    {
        if (preg_match('~https?://|www\.~i', $name) === 1) {
            return true;
        }

        // Only reject bare domains when they occupy the entire name field.
        // Spaces, initials, apostrophes and non-Latin names remain valid.
        return preg_match(
            '~^(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?\.)+(?:[\p{L}]{2,63}|xn--[a-z0-9-]{2,59})(?::[0-9]{1,5})?(?:[/?#][^\s]*)?$~iu',
            $name,
        ) === 1;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
