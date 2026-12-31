<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Payload;

/**
 * Evaluates delivery filter conditions against a webhook payload.
 *
 * A condition is ['path' => 'data.order.total', 'operator' => 'gt',
 * 'value' => 100]. Paths with "*" reach several values: positive operators
 * hold when ANY value matches, negative ones (neq, not_in, not_contains)
 * when NONE does. Numeric operators compare numbers only (money strings
 * such as "12.50" count); anything else does not match. String comparison
 * is exact and case sensitive.
 */
final class ConditionEvaluator
{
    public const OPERATORS = [
        'eq', 'neq', 'gt', 'gte', 'lt', 'lte',
        'in', 'not_in', 'contains', 'not_contains', 'starts_with',
        'exists', 'missing',
    ];

    public const MAX_CONDITIONS = 20;

    public const MAX_LIST = 100;

    public const MAX_STRING = 500;

    private const NEGATIVE = ['neq' => 'eq', 'not_in' => 'in', 'not_contains' => 'contains'];

    /**
     * @param  array<int, array<string, mixed>>  $conditions
     * @param  array<mixed>  $payload
     */
    public static function passes(array $conditions, string $match, array $payload): bool
    {
        if ($conditions === []) {
            return true;
        }

        foreach ($conditions as $condition) {
            $result = self::holds($condition, $payload);

            if ($match === 'any' && $result) {
                return true;
            }

            if ($match !== 'any' && ! $result) {
                return false;
            }
        }

        return $match !== 'any';
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<mixed>  $payload
     */
    public static function holds(array $condition, array $payload): bool
    {
        $path = (string) ($condition['path'] ?? '');
        $operator = (string) ($condition['operator'] ?? '');
        $expected = $condition['value'] ?? null;

        if (! PayloadPath::isValid($path) || ! in_array($operator, self::OPERATORS, true)) {
            return false;
        }

        $values = PayloadPath::values($payload, $path);

        if ($operator === 'exists') {
            return array_filter($values, fn ($value) => $value !== null) !== [];
        }

        if ($operator === 'missing') {
            return array_filter($values, fn ($value) => $value !== null) === [];
        }

        if (isset(self::NEGATIVE[$operator])) {
            $positive = self::NEGATIVE[$operator];

            foreach ($values as $value) {
                if (self::compare($positive, $value, $expected)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($values as $value) {
            if (self::compare($operator, $value, $expected)) {
                return true;
            }
        }

        return false;
    }

    private static function compare(string $operator, mixed $actual, mixed $expected): bool
    {
        return match ($operator) {
            'eq' => self::equals($actual, $expected),
            'gt', 'gte', 'lt', 'lte' => self::numeric($operator, $actual, $expected),
            'in' => is_array($expected) && array_filter($expected, fn ($option) => self::equals($actual, $option)) !== [],
            'contains' => self::contains($actual, $expected),
            'starts_with' => is_scalar($actual) && is_scalar($expected) && (string) $expected !== ''
                && str_starts_with(self::text($actual), self::text($expected)),
            default => false,
        };
    }

    private static function equals(mixed $actual, mixed $expected): bool
    {
        if ($expected === null || $actual === null) {
            return $expected === $actual;
        }

        if (is_array($actual) || is_array($expected)) {
            return false;
        }

        if (is_numeric($actual) && is_numeric($expected) && ! is_bool($actual) && ! is_bool($expected)) {
            // Compare numeric strings and integers directly so adjacent
            // 64-bit IDs are not rounded to the same floating-point value.
            return ($actual <=> $expected) === 0;
        }

        return self::text($actual) === self::text($expected);
    }

    private static function numeric(string $operator, mixed $actual, mixed $expected): bool
    {
        if (is_bool($actual) || is_bool($expected) || ! is_numeric($actual) || ! is_numeric($expected)) {
            return false;
        }

        return match ($operator) {
            'gt' => $actual > $expected,
            'gte' => $actual >= $expected,
            'lt' => $actual < $expected,
            'lte' => $actual <= $expected,
        };
    }

    private static function contains(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if (self::equals($item, $expected)) {
                    return true;
                }
            }

            return false;
        }

        if (! is_scalar($actual) || ! is_scalar($expected) || (string) $expected === '') {
            return false;
        }

        return str_contains(self::text($actual), self::text($expected));
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    /**
     * Validation errors for a list of conditions, keyed like
     * "conditions.0.path". Empty when the list is acceptable.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $conditions): array
    {
        if (! is_array($conditions) || ! array_is_list($conditions)) {
            return ['conditions' => 'Conditions must be a list.'];
        }

        if (count($conditions) > self::MAX_CONDITIONS) {
            return ['conditions' => 'At most '.self::MAX_CONDITIONS.' conditions per filter.'];
        }

        $errors = [];

        foreach ($conditions as $i => $condition) {
            if (! is_array($condition)) {
                $errors["conditions.{$i}"] = 'Each condition needs a path, an operator and (for most operators) a value.';

                continue;
            }

            if (! PayloadPath::isValid((string) ($condition['path'] ?? ''))) {
                $errors["conditions.{$i}.path"] = 'Use a dot path such as data.order.status (letters, digits, _ and -, or * for every item).';
            }

            $operator = $condition['operator'] ?? null;

            if (! in_array($operator, self::OPERATORS, true)) {
                $errors["conditions.{$i}.operator"] = 'Unknown operator.';

                continue;
            }

            if (in_array($operator, ['exists', 'missing'], true)) {
                continue;
            }

            $value = $condition['value'] ?? null;

            if (in_array($operator, ['in', 'not_in'], true)) {
                if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MAX_LIST
                    || array_filter($value, fn ($v) => ! self::scalarOk($v)) !== []) {
                    $errors["conditions.{$i}.value"] = 'Give a list of 1 to '.self::MAX_LIST.' values.';
                }

                continue;
            }

            if (in_array($operator, ['gt', 'gte', 'lt', 'lte'], true) && (! is_numeric($value) || is_bool($value))) {
                $errors["conditions.{$i}.value"] = 'Give a number.';

                continue;
            }

            if (! self::scalarOk($value) || (in_array($operator, ['contains', 'not_contains', 'starts_with'], true) && (string) $value === '')) {
                $errors["conditions.{$i}.value"] = 'Give a value (text up to '.self::MAX_STRING.' characters, a number, true, false or null).';
            }
        }

        return $errors;
    }

    private static function scalarOk(mixed $value): bool
    {
        return $value === null || is_bool($value) || is_int($value) || is_float($value)
            || (is_string($value) && mb_strlen($value) <= self::MAX_STRING);
    }
}
