<?php
/**
 * Capstone Nexus - Input Validation & Sanitization Engine
 */

declare(strict_types=1);

namespace CapstoneNexus\Security;

class Validator {
    private array $errors = [];

    public function __construct(private array $data) {}

    public function required(string $field, ?string $label = null): self {
        $val = trim((string)($this->data[$field] ?? ''));
        if ($val === '') {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} is required.";
        }
        return $this;
    }

    public function email(string $field, ?string $label = null): self {
        $val = trim((string)($this->data[$field] ?? ''));
        if ($val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} must be a valid email address.";
        }
        return $this;
    }

    public function minLength(string $field, int $min, ?string $label = null): self {
        $val = (string)($this->data[$field] ?? '');
        if (mb_strlen($val) < $min) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} must be at least {$min} characters long.";
        }
        return $this;
    }

    public function maxLength(string $field, int $max, ?string $label = null): self {
        $val = (string)($this->data[$field] ?? '');
        if (mb_strlen($val) > $max) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} cannot exceed {$max} characters.";
        }
        return $this;
    }

    public function inArray(string $field, array $allowed, ?string $label = null): self {
        $val = $this->data[$field] ?? null;
        if ($val !== null && !in_array($val, $allowed, true)) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} contains an invalid selection.";
        }
        return $this;
    }

    public function numericRange(string $field, float $min, float $max, ?string $label = null): self {
        $val = $this->data[$field] ?? null;
        if ($val === null || !is_numeric($val) || (float)$val < $min || (float)$val > $max) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} must be a number between {$min} and {$max}.";
        }
        return $this;
    }

    public function dateAfter(string $field, string $otherField, ?string $label = null): self {
        $d1 = $this->data[$field] ?? null;
        $d2 = $this->data[$otherField] ?? null;
        if ($d1 && $d2 && strtotime((string)$d1) <= strtotime((string)$d2)) {
            $name = $label ?? ucfirst(str_replace('_', ' ', $field));
            $this->errors[$field] = "{$name} must be a date after " . ucfirst(str_replace('_', ' ', $otherField)) . ".";
        }
        return $this;
    }

    public function isValid(): bool {
        return empty($this->errors);
    }

    public function getErrors(): array {
        return $this->errors;
    }

    public function getFirstError(): ?string {
        return empty($this->errors) ? null : reset($this->errors);
    }

    /**
     * Sanitize output string to prevent XSS.
     */
    public static function e(?string $str): string {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Prevent CSV Formula Injection (=, +, -, @)
     */
    public static function sanitizeCsvCell(?string $str): string {
        $str = (string)$str;
        if (preg_match('/^[=\+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Validate password complexity: 8-72 chars, uppercase, lowercase, digit, special char.
     */
    public static function passwordStrength(string $password): ?string {
        $len = strlen($password);
        if ($len < 8) {
            return 'Password must be at least 8 characters long.';
        }
        if ($len > 72) {
            return 'Password must be 72 characters or fewer.';
        }
        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^A-Za-z0-9]/', $password)) {
            return 'Password must include uppercase, lowercase, a number, and a special character.';
        }
        return null;
    }
}
