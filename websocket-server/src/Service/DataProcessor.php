<?php

declare(strict_types=1);

namespace WebSocketServer\Service;

class DataProcessor
{
    private const MAX_DEPTH = 32;
    private array $validators = [];
    private array $transformers = [];

    public function __construct()
    {
        $this->registerDefaultValidators();
        $this->registerDefaultTransformers();
    }

    private function registerDefaultValidators(): void
    {
        $this->validators = [
            'string' => fn($value) => is_string($value),
            'integer' => fn($value) => is_int($value),
            'float' => fn($value) => is_float($value) || is_int($value),
            'boolean' => fn($value) => is_bool($value),
            'array' => fn($value) => is_array($value),
            'email' => fn($value) => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'url' => fn($value) => filter_var($value, FILTER_VALIDATE_URL) !== false,
            'ip' => fn($value) => filter_var($value, FILTER_VALIDATE_IP) !== false,
            'json' => function ($value) {
                if (!is_string($value)) {
                    return false;
                }
                json_decode($value);
                return json_last_error() === JSON_ERROR_NONE;
            },
            'uuid' => fn($value) => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value),
            'alphanumeric' => fn($value) => preg_match('/^[a-zA-Z0-9]+$/', $value),
            'date' => fn($value) => strtotime($value) !== false,
            'min' => fn($value, $min) => $value >= $min,
            'max' => fn($value, $max) => $value <= $max,
            'min_length' => fn($value, $min) => strlen((string)$value) >= $min,
            'max_length' => fn($value, $max) => strlen((string)$value) <= $max,
            'regex' => fn($value, $pattern) => preg_match($pattern, $value),
            'in' => fn($value, $allowed) => in_array($value, (array)$allowed),
            'not_in' => fn($value, $forbidden) => !in_array($value, (array)$forbidden),
        ];
    }

    private function registerDefaultTransformers(): void
    {
        $this->transformers = [
            'trim' => fn($value) => is_string($value) ? trim($value) : $value,
            'lowercase' => fn($value) => is_string($value) ? strtolower($value) : $value,
            'uppercase' => fn($value) => is_string($value) ? strtoupper($value) : $value,
            'capitalize' => fn($value) => is_string($value) ? ucfirst($value) : $value,
            'int' => fn($value) => (int)$value,
            'float' => fn($value) => (float)$value,
            'bool' => fn($value) => (bool)$value,
            'string' => fn($value) => (string)$value,
            'array' => fn($value) => is_array($value) ? $value : [$value],
            'json_encode' => fn($value) => json_encode($value),
            'json_decode' => fn($value) => is_string($value) ? json_decode($value, true) : $value,
            'escape_html' => fn($value) => is_string($value) ? htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value,
            'strip_tags' => fn($value) => is_string($value) ? strip_tags($value) : $value,
            'base64_encode' => fn($value) => base64_encode((string)$value),
            'base64_decode' => fn($value) => base64_decode((string)$value),
            'md5' => fn($value) => md5((string)$value),
            'sha256' => fn($value) => hash('sha256', (string)$value),
        ];
    }

    public function validate(array $data, array $rules): array
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $value = $data[$field] ?? null;
            $isRequired = in_array('required', (array)$fieldRules);

            if ($value === null) {
                if ($isRequired) {
                    $errors[$field][] = "Field '{$field}' is required";
                }
                continue;
            }

            $fieldErrors = $this->validateField($field, $value, (array)$fieldRules);
            if (!empty($fieldErrors)) {
                $errors[$field] = $fieldErrors;
            } else {
                $validated[$field] = $value;
            }
        }

        return [
            'valid' => empty($errors),
            'data' => $validated,
            'errors' => $errors,
        ];
    }

    private function validateField(string $field, mixed $value, array $rules): array
    {
        $errors = [];

        foreach ($rules as $rule => $params) {
            if (is_int($rule)) {
                $rule = $params;
                $params = [];
            }

            if ($rule === 'required') {
                continue;
            }

            if (!isset($this->validators[$rule])) {
                continue;
            }

            $validator = $this->validators[$rule];
            $isValid = is_array($params) 
                ? $validator($value, ...$params) 
                : $validator($value, $params);

            if (!$isValid) {
                $errors[] = "Field '{$field}' failed validation rule: {$rule}";
            }
        }

        return $errors;
    }

    public function transform(array $data, array $transformations): array
    {
        $transformed = [];

        foreach ($transformations as $field => $transforms) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];

            foreach ((array)$transforms as $transform => $params) {
                if (is_int($transform)) {
                    $transform = $params;
                    $params = [];
                }

                if (!isset($this->transformers[$transform])) {
                    continue;
                }

                $transformer = $this->transformers[$transform];
                $value = is_array($params)
                    ? $transformer($value, ...$params)
                    : $transformer($value, $params);
            }

            $transformed[$field] = $value;
        }

        return array_merge($data, $transformed);
    }

    public function sanitize(array $data, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $sanitized = [];

        foreach ($data as $key => $value) {
            $key = $this->sanitizeString((string)$key);

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitize($value, $depth + 1);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeString($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function sanitizeString(string $value): string
    {
        $value = trim($value);
        $value = stripslashes($value);
        $value = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $value;
    }

    public function normalize(array $data, array $defaults): array
    {
        $normalized = $defaults;

        foreach ($data as $key => $value) {
            if (array_key_exists($key, $defaults)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    public function flatten(array $array, string $prefix = ''): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            $newKey = $prefix === '' ? $key : "{$prefix}.{$key}";

            if (is_array($value) && !empty($value)) {
                $result = array_merge($result, $this->flatten($value, $newKey));
            } else {
                $result[$newKey] = $value;
            }
        }

        return $result;
    }

    public function unflatten(array $array): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            $keys = explode('.', $key);
            $current = &$result;

            foreach ($keys as $k) {
                if (!isset($current[$k])) {
                    $current[$k] = [];
                }
                $current = &$current[$k];
            }

            $current = $value;
        }

        return $result;
    }

    public function filterNull(array $data): array
    {
        return array_filter($data, fn($value) => $value !== null);
    }

    public function filterEmpty(array $data): array
    {
        return array_filter($data, fn($value) => !empty($value) || $value === '0');
    }

    public function mapKeys(array $data, array $keyMap): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $newKey = $keyMap[$key] ?? $key;
            $result[$newKey] = $value;
        }

        return $result;
    }

    public function registerValidator(string $name, callable $validator): void
    {
        $this->validators[$name] = $validator;
    }

    public function registerTransformer(string $name, callable $transformer): void
    {
        $this->transformers[$name] = $transformer;
    }
}
