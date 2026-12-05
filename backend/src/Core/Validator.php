<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small declarative validator.
 *
 *   $v = Validator::make($request->all(), [
 *       'email'    => 'required|email|max:190',
 *       'password' => 'required|min:8|max:200',
 *   ]);
 *   $v->validate(); // throws HttpException::validation() on failure
 */
final class Validator
{
    private array $errors = [];

    private function __construct(private array $data, private array $rules)
    {
    }

    public static function make(array $data, array $rules): self
    {
        $validator = new self($data, $rules);
        foreach ($rules as $field => $ruleString) {
            $validator->checkField((string) $field, (string) $ruleString);
        }
        return $validator;
    }

    private function value(string $field): mixed
    {
        return $this->data[$field] ?? null;
    }

    private function checkField(string $field, string $ruleString): void
    {
        $value = $this->value($field);
        $rules = array_filter(explode('|', $ruleString), static fn($r) => $r !== '');
        $isRequired = in_array('required', $rules, true);

        // Optional fields are only validated when a value is actually present.
        if (!$isRequired && $this->isEmpty($value)) {
            return;
        }

        // A field declared as a number is compared numerically by min/max; every
        // other field is measured by its length.
        $numeric = false;
        foreach ($rules as $rule) {
            if (in_array(explode(':', $rule, 2)[0], ['int', 'integer', 'numeric', 'number'], true)) {
                $numeric = true;
            }
        }

        foreach ($rules as $rule) {
            [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
            $this->apply($field, $value, $name, $arg, $numeric);
        }
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || (is_array($value) && $value === []);
    }

    private function apply(string $field, mixed $value, string $rule, ?string $arg, bool $numeric = false): void
    {
        $isEmpty = $value === null || $value === '' || (is_array($value) && $value === []);
        switch ($rule) {
            case 'required':
                if ($isEmpty) {
                    $this->addError($field, 'This field is required.');
                }
                break;
            case 'nullable':
                break;
            case 'string':
                if ($value !== null && !is_string($value)) {
                    $this->addError($field, 'This field must be text.');
                }
                break;
            case 'int':
            case 'integer':
                if ($value !== null && $value !== '' && !is_numeric($value)) {
                    $this->addError($field, 'This field must be a number.');
                }
                break;
            case 'numeric':
                if ($value !== null && $value !== '' && !is_numeric($value)) {
                    $this->addError($field, 'This field must be a number.');
                }
                break;
            case 'bool':
            case 'boolean':
                if ($value !== null && !is_bool($value) && !in_array((string) $value, ['0', '1', 'true', 'false'], true)) {
                    $this->addError($field, 'This field must be true or false.');
                }
                break;
            case 'email':
                if (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $this->addError($field, 'Enter a valid email address.');
                }
                break;
            case 'phone':
                if (!is_string($value) || preg_match('/^\+?[0-9\s\-().]{6,20}$/', $value) !== 1) {
                    $this->addError($field, 'Enter a valid phone number.');
                }
                break;
            case 'min':
                if ($this->compareSize($value, $numeric) < (float) $arg) {
                    $this->addError($field, 'This field must be at least ' . $arg . '.');
                }
                break;
            case 'max':
                if ($this->compareSize($value, $numeric) > (float) $arg) {
                    $this->addError($field, 'This field must be at most ' . $arg . '.');
                }
                break;
            case 'between':
                $parts = explode(',', (string) $arg);
                $size = $this->compareSize($value, $numeric);
                if (isset($parts[0], $parts[1]) && ($size < (float) $parts[0] || $size > (float) $parts[1])) {
                    $this->addError($field, 'This field must be between ' . $parts[0] . ' and ' . $parts[1] . '.');
                }
                break;
            case 'in':
                $allowed = explode(',', (string) $arg);
                if (!in_array((string) $value, $allowed, true)) {
                    $this->addError($field, 'Choose one of: ' . implode(', ', $allowed) . '.');
                }
                break;
            case 'regex':
                if (!is_string($value) || @preg_match((string) $arg, $value) !== 1) {
                    $this->addError($field, 'This field has an invalid format.');
                }
                break;
            case 'array':
                if (!is_array($value)) {
                    $this->addError($field, 'This field must be a list.');
                }
                break;
            case 'confirmed':
                if ($value !== ($this->data[$field . '_confirmation'] ?? null)) {
                    $this->addError($field, 'The confirmation does not match.');
                }
                break;
            case 'url':
                if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                    $this->addError($field, 'Enter a valid URL.');
                }
                break;
            case 'accepted':
                if (!in_array((string) $value, ['yes', 'on', '1', 'true', true], true)) {
                    $this->addError($field, 'You must accept this.');
                }
                break;
            case 'date':
                if (!is_string($value) || strtotime($value) === false) {
                    $this->addError($field, 'Enter a valid date.');
                }
                break;
            default:
                break;
        }
    }

    /**
     * The size used by min/max: the numeric value for a number field, the
     * length for text, the count for a list.
     */
    private function compareSize(mixed $value, bool $numeric): float
    {
        if ($numeric && is_numeric($value)) {
            return (float) $value;
        }
        return $this->measure($value);
    }

    private function measure(mixed $value): float
    {
        if (is_array($value)) {
            return (float) count($value);
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            return (float) mb_strlen($value);
        }
        return 0.0;
    }

    private function addError(string $field, string $message): void
    {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = $message;
        }
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /** @throws HttpException */
    public function validate(): array
    {
        if ($this->fails()) {
            throw HttpException::validation($this->errors);
        }
        return $this->data;
    }
}
