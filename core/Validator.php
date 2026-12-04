<?php
declare(strict_types=1);

/**
 * Tiny rule-based validator.
 * Rules: required, nullable, string, int, numeric, bool, date, time, phone, email,
 *        min:x, max:x, in:a,b,c, between:x,y
 */
final class Validator
{
    public static function make(array $data, array $rules): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleStr) {
            $rules_ = explode('|', $ruleStr);
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $isEmpty = $value === null || $value === '' || (is_array($value) && !$value);

            if ($isEmpty) {
                if (in_array('required', $rules_, true)) {
                    $errors[$field] = 'This field is required.';
                } elseif (array_key_exists($field, $data)) {
                    $clean[$field] = null;
                }
                continue;
            }

            foreach ($rules_ as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = null;
                switch ($name) {
                    case 'string':
                        if (!is_scalar($value)) { $err = 'Must be text.'; } else { $value = strip_tags((string) $value); }
                        break;
                    case 'int':
                        if (filter_var($value, FILTER_VALIDATE_INT) === false) { $err = 'Must be a whole number.'; } else { $value = (int) $value; }
                        break;
                    case 'numeric':
                        if (!is_numeric($value)) { $err = 'Must be a number.'; } else { $value = (float) $value; }
                        break;
                    case 'bool':
                        $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                        break;
                    case 'date':
                        $d = DateTime::createFromFormat('Y-m-d', (string) $value);
                        if (!$d || $d->format('Y-m-d') !== $value) { $err = 'Use date format YYYY-MM-DD.'; }
                        break;
                    case 'time':
                        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $value)) { $err = 'Use time format HH:MM.'; }
                        break;
                    case 'phone':
                        $p = normalize_phone((string) $value);
                        if (!$p) { $err = 'Enter a valid 10-digit Indian mobile number.'; } else { $value = $p; }
                        break;
                    case 'email':
                        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) { $err = 'Enter a valid email.'; }
                        break;
                    case 'min':
                        if (is_numeric($value) && !is_string($value) ? $value < (float) $arg : mb_strlen((string) $value) < (int) $arg) {
                            $err = is_numeric($value) && !is_string($value) ? "Must be at least $arg." : "Must be at least $arg characters.";
                        }
                        break;
                    case 'max':
                        if (is_numeric($value) && !is_string($value) ? $value > (float) $arg : mb_strlen((string) $value) > (int) $arg) {
                            $err = is_numeric($value) && !is_string($value) ? "Must be at most $arg." : "Must be at most $arg characters.";
                        }
                        break;
                    case 'in':
                        if (!in_array((string) $value, explode(',', (string) $arg), true)) { $err = 'Invalid option.'; }
                        break;
                }
                if ($err) {
                    $errors[$field] = $err;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $clean[$field] = $value;
            }
        }
        if ($errors) {
            throw ApiException::validation($errors);
        }
        return $clean;
    }
}
