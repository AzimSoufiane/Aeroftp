<?php
declare(strict_types=1);

namespace AeroFTP\Core;

/** Validation simple des entrées ; accumule les erreurs par champ. */
final class Validator
{
    private array $errors = [];

    public function __construct(private array $data)
    {
    }

    public function str(string $key): string
    {
        $v = $this->data[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    public function raw(string $key): string
    {
        $v = $this->data[$key] ?? '';
        return is_string($v) ? $v : '';
    }

    public function bool(string $key): bool
    {
        return in_array($this->data[$key] ?? '', ['1', 'on', 'true', 1, true], true);
    }

    public function required(string $key, string $label): self
    {
        if ($this->str($key) === '') {
            $this->error($key, "$label est obligatoire.");
        }
        return $this;
    }

    public function maxLength(string $key, int $max, string $label): self
    {
        if (mb_strlen($this->str($key)) > $max) {
            $this->error($key, "$label : $max caractères maximum.");
        }
        return $this;
    }

    public function minLength(string $key, int $min, string $label): self
    {
        if (mb_strlen($this->raw($key)) < $min) {
            $this->error($key, "$label : $min caractères minimum.");
        }
        return $this;
    }

    public function regex(string $key, string $pattern, string $message): self
    {
        if ($this->str($key) !== '' && !preg_match($pattern, $this->str($key))) {
            $this->error($key, $message);
        }
        return $this;
    }

    public function email(string $key): self
    {
        if ($this->str($key) !== '' && !filter_var($this->str($key), FILTER_VALIDATE_EMAIL)) {
            $this->error($key, 'Adresse e-mail invalide.');
        }
        return $this;
    }

    public function in(string $key, array $allowed, string $label): self
    {
        if (!in_array($this->str($key), $allowed, true)) {
            $this->error($key, "$label invalide.");
        }
        return $this;
    }

    public function intRange(string $key, int $min, int $max, string $label, bool $optional = true): self
    {
        $v = $this->str($key);
        if ($v === '' && $optional) {
            return $this;
        }
        if (filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
            $this->error($key, "$label doit être un entier entre $min et $max.");
        }
        return $this;
    }

    public function error(string $key, string $message): void
    {
        $this->errors[$key] ??= $message;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function errors(): array
    {
        return $this->errors;
    }
}
