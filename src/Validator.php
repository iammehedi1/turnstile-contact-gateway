<?php

declare(strict_types=1);

namespace ContactGateway;

/**
 * Bounded request validation. Returns cleaned values or field errors.
 * Limits are deliberately small: a contact form never needs more.
 */
final class Validator
{
    public const LIMITS = [
        'name' => [1, 100],
        'email' => [3, 254],
        'subject' => [0, 150],
        'message' => [10, 5000],
        'token' => [1, 2048],
    ];

    /**
     * @param array<mixed> $input
     * @return array{0: array<string,string>, 1: array<string,string>} [clean values, errors]
     */
    public static function validate(array $input): array
    {
        $clean = [];
        $errors = [];

        foreach (self::LIMITS as $field => [$min, $max]) {
            $raw = $input[$field] ?? '';
            if (!is_string($raw)) {
                $errors[$field] = 'Must be text.';
                continue;
            }
            $value = trim($raw);
            $length = mb_strlen($value, 'UTF-8');
            if (!mb_check_encoding($value, 'UTF-8')) {
                $errors[$field] = 'Must be valid UTF-8 text.';
            } elseif ($length === 0 && $min > 0) {
                $errors[$field] = self::REQUIRED[$field] ?? 'This field is required.';
            } elseif ($length < $min) {
                $errors[$field] = "Use at least $min characters.";
            } elseif ($length > $max) {
                $errors[$field] = "Use $max characters or fewer.";
            } elseif (preg_match($field === 'message' ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value) === 1) {
                // Single-line fields reject CR/LF, which also blocks header injection in the mail.
                $errors[$field] = $field === 'message' ? 'Remove control characters.' : 'Use a single line without control characters.';
            }
            $clean[$field] = $value;
        }

        if (!isset($errors['email']) && filter_var($clean['email'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter an email address like name@example.com.';
        }

        $key = $input['idempotency_key'] ?? null;
        if ($key !== null && $key !== '') {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key) !== 1) {
                $errors['idempotency_key'] = 'Use 16-64 letters, digits, dashes or underscores.';
            } else {
                $clean['idempotency_key'] = $key;
            }
        }

        return [$clean, $errors];
    }

    private const REQUIRED = [
        'name' => 'Enter your name.',
        'email' => 'Enter your email address.',
        'message' => 'Enter a message.',
        'token' => 'Complete the verification check.',
    ];
}
