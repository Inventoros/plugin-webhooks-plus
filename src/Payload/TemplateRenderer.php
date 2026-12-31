<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Payload;

use JsonException;

/**
 * Renders a payload template. Data in, JSON out; no code runs.
 *
 * Two modes:
 *
 *  - "fields": {"fields": ["id", "event", "data.order.order_number",
 *    "data.order.items.*.sku"]} keeps only those paths (with their
 *    nesting). Missing fields are left out.
 *
 *  - "map": {"template": {...any JSON...}} copies the JSON and fills
 *    placeholders in string values. A string that is exactly one
 *    placeholder, "{{ data.order.total }}", becomes that value with its type
 *    (number, list, object, null when missing); placeholders inside longer
 *    text, "Order {{ data.order.order_number }}", are written as text.
 *    Object keys are copied literally. A placeholder may pipe through a
 *    fixed set of filters: default:<json literal>, upper, lower, trim,
 *    string, int, float, bool, json, join:"<sep>", count, first, last,
 *    round:<digits>. Unknown filters are a validation error.
 *
 * Values are inserted into a PHP structure and encoded with json_encode,
 * so payload text can never break out of a string or add keys, and
 * placeholders in payload values are not evaluated (one pass, template
 * only). Why not Twig or another template engine: none ships with
 * Inventoros (a plugin cannot add a composer dependency), and a sandboxed
 * engine is still a language with an attack surface; a webhook body only
 * needs field selection and reshaping.
 */
final class TemplateRenderer
{
    public const MODES = ['fields', 'map'];

    public const MAX_FIELDS = 200;

    public const MAX_DEPTH = 12;

    public const MAX_NODES = 2000;

    public const MAX_PLACEHOLDERS = 500;

    public const MAX_OUTPUT_BYTES = 1048576;

    public const FILTERS = ['default', 'upper', 'lower', 'trim', 'string', 'int', 'float', 'bool', 'json', 'join', 'count', 'first', 'last', 'round'];

    private const PLACEHOLDER = '/\{\{\s*(.+?)\s*\}\}/s';

    private const WHOLE = '/^\{\{\s*(.+?)\s*\}\}$/s';

    /**
     * Render to the JSON body that is signed and sent.
     *
     * @param  array<mixed>  $definition
     * @param  array<mixed>  $payload
     *
     * @throws TemplateException When the definition is invalid or the output too large
     */
    public static function render(string $mode, array $definition, array $payload): string
    {
        // Keep rendering already-saved templates that relied on argument
        // coercion. Editing or saving one requires explicit arguments.
        $errors = self::validate($mode, $definition, false);

        if ($errors !== []) {
            throw new TemplateException(implode(' ', $errors));
        }

        $output = $mode === 'fields'
            ? self::pickFields($definition['fields'], $payload)
            : self::fill($definition['template'], $payload);

        try {
            $json = json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $e) {
            throw new TemplateException('The rendered payload is not valid JSON: '.$e->getMessage());
        }

        if (strlen($json) > self::MAX_OUTPUT_BYTES) {
            throw new TemplateException('The rendered payload is larger than 1 MB.');
        }

        return $json;
    }

    /**
     * Validation errors for a template definition; empty when it is fine.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $mode, mixed $definition): array
    {
        return self::validate($mode, $definition, true);
    }

    private static function validate(mixed $mode, mixed $definition, bool $strictArguments): array
    {
        if (! in_array($mode, self::MODES, true)) {
            return ['mode' => 'Choose "fields" or "map".'];
        }

        if (! is_array($definition)) {
            return ['definition' => 'The template must be a JSON object.'];
        }

        if ($mode === 'fields') {
            $fields = $definition['fields'] ?? null;

            if (! is_array($fields) || ! array_is_list($fields) || $fields === [] || count($fields) > self::MAX_FIELDS) {
                return ['definition.fields' => 'List 1 to '.self::MAX_FIELDS.' field paths.'];
            }

            foreach ($fields as $i => $field) {
                if (! is_string($field) || ! PayloadPath::isValid($field)) {
                    return ["definition.fields.{$i}" => 'Use a dot path such as data.order.status.'];
                }
            }

            return [];
        }

        if (! array_key_exists('template', $definition)) {
            return ['definition.template' => 'Give the JSON to send, with {{ path }} placeholders.'];
        }

        $nodes = 0;
        $placeholders = 0;
        $error = self::checkNode($definition['template'], 0, $nodes, $placeholders, $strictArguments);

        return $error === null ? [] : ['definition.template' => $error];
    }

    private static function checkNode(mixed $node, int $depth, int &$nodes, int &$placeholders, bool $strictArguments): ?string
    {
        if (++$nodes > self::MAX_NODES) {
            return 'The template has more than '.self::MAX_NODES.' values.';
        }

        if ($depth > self::MAX_DEPTH) {
            return 'The template is nested more than '.self::MAX_DEPTH.' levels deep.';
        }

        if (is_array($node)) {
            foreach ($node as $key => $child) {
                if (is_string($key) && mb_strlen($key) > 200) {
                    return 'Object keys are at most 200 characters.';
                }

                $error = self::checkNode($child, $depth + 1, $nodes, $placeholders, $strictArguments);

                if ($error !== null) {
                    return $error;
                }
            }

            return null;
        }

        if (! is_string($node)) {
            return null;
        }

        if (preg_match_all(self::PLACEHOLDER, $node, $matches) === false) {
            return 'A placeholder could not be read.';
        }

        foreach ($matches[1] as $expression) {
            if (++$placeholders > self::MAX_PLACEHOLDERS) {
                return 'The template has more than '.self::MAX_PLACEHOLDERS.' placeholders.';
            }

            $error = self::checkExpression($expression, $strictArguments);

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function checkExpression(string $expression, bool $strictArguments): ?string
    {
        $parts = self::split($expression);
        $path = array_shift($parts);

        if ($path === null || ! PayloadPath::isValid($path)) {
            return "\"{{ {$expression} }}\" does not start with a dot path such as data.order.status.";
        }

        foreach ($parts as $filter) {
            [$name, $argument, $hasArgument] = self::parseFilter($filter);

            if (! in_array($name, self::FILTERS, true)) {
                return "Unknown filter \"{$name}\" in \"{{ {$expression} }}\".";
            }

            if (in_array($name, ['default', 'join', 'round'], true) && ! $hasArgument) {
                return "The {$name} filter needs a value, for example {$name}:".($name === 'round' ? '2' : '"x"').'.';
            }

            if ($hasArgument && $argument === self::INVALID) {
                return "The value after {$name}: must be a JSON literal (\"text\", 12, true, false or null).";
            }

            if ($strictArguments && $hasArgument) {
                if ($name === 'round' && (! is_int($argument) || $argument < 0 || $argument > 10)) {
                    return 'Give round a whole number of decimal places from 0 to 10.';
                }
                if ($name === 'join' && ! is_string($argument)) {
                    return 'Give join a text separator in double quotes.';
                }
                if (! in_array($name, ['default', 'join', 'round'], true)) {
                    return "The {$name} filter takes no argument.";
                }
            }
        }

        return null;
    }

    private const INVALID = "\0invalid";

    /**
     * Split "path | filter:arg | filter" on pipes outside quoted strings.
     *
     * @return array<int, string>
     */
    private static function split(string $expression): array
    {
        $parts = [];
        $buffer = '';
        $quoted = false;
        $escaped = false;

        foreach (mb_str_split($expression) as $char) {
            if ($quoted) {
                $buffer .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }

                continue;
            }

            if ($char === '"') {
                $quoted = true;
                $buffer .= $char;

                continue;
            }

            if ($char === '|') {
                $parts[] = trim($buffer);
                $buffer = '';

                continue;
            }

            $buffer .= $char;
        }

        $parts[] = trim($buffer);

        return $parts;
    }

    /**
     * @return array{0: string, 1: mixed, 2: bool} [name, argument, has argument]
     */
    private static function parseFilter(string $filter): array
    {
        $colon = strpos($filter, ':');

        if ($colon === false) {
            return [trim($filter), null, false];
        }

        $name = trim(substr($filter, 0, $colon));
        $raw = trim(substr($filter, $colon + 1));

        try {
            $argument = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [$name, self::INVALID, true];
        }

        if (! is_scalar($argument) && $argument !== null) {
            return [$name, self::INVALID, true];
        }

        return [$name, $argument, true];
    }

    /**
     * @param  array<int, string>  $fields
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private static function pickFields(array $fields, array $payload): array
    {
        $output = [];

        foreach ($fields as $field) {
            $picked = self::pick($payload, explode('.', $field));

            if ($picked !== null) {
                $output = array_replace_recursive($output, $picked);
            }
        }

        return $output;
    }

    /**
     * The part of $source the remaining segments select, keeping its
     * nesting, or null when nothing matches.
     *
     * @param  array<int, string>  $segments
     */
    private static function pick(mixed $source, array $segments): ?array
    {
        $segment = array_shift($segments);

        if (! is_array($source)) {
            return null;
        }

        if ($segment === '*') {
            $picked = [];

            foreach ($source as $key => $child) {
                if ($segments === []) {
                    $picked[$key] = $child;

                    continue;
                }

                $part = self::pick($child, $segments);

                if ($part !== null) {
                    $picked[$key] = $part;
                }
            }

            return $picked === [] ? null : $picked;
        }

        if (! array_key_exists($segment, $source)) {
            return null;
        }

        if ($segments === []) {
            return [$segment => $source[$segment]];
        }

        $part = self::pick($source[$segment], $segments);

        return $part === null ? null : [$segment => $part];
    }

    /**
     * @param  array<mixed>  $payload
     */
    private static function fill(mixed $node, array $payload): mixed
    {
        if (is_array($node)) {
            $out = [];

            foreach ($node as $key => $child) {
                $out[$key] = self::fill($child, $payload);
            }

            return $out;
        }

        if (! is_string($node)) {
            return $node;
        }

        if (preg_match(self::WHOLE, $node, $whole) === 1 && substr_count($node, '{{') === 1) {
            return self::evaluate($whole[1], $payload);
        }

        return preg_replace_callback(
            self::PLACEHOLDER,
            fn (array $match) => self::stringify(self::evaluate($match[1], $payload)),
            $node,
        );
    }

    /**
     * @param  array<mixed>  $payload
     */
    private static function evaluate(string $expression, array $payload): mixed
    {
        $parts = self::split($expression);
        [, $value] = PayloadPath::get($payload, (string) array_shift($parts));

        foreach ($parts as $filter) {
            [$name, $argument] = self::parseFilter($filter);
            $value = self::apply($name, $value, $argument);
        }

        return $value;
    }

    private static function apply(string $name, mixed $value, mixed $argument): mixed
    {
        return match ($name) {
            'default' => ($value === null || $value === '' || $value === []) ? $argument : $value,
            'upper' => is_scalar($value) ? mb_strtoupper((string) $value) : $value,
            'lower' => is_scalar($value) ? mb_strtolower((string) $value) : $value,
            'trim' => is_scalar($value) ? trim((string) $value) : $value,
            'string' => self::stringify($value),
            'int' => is_numeric($value) ? (int) $value : null,
            'float' => is_numeric($value) ? (float) $value : null,
            'bool' => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
            'json' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'join' => is_array($value) ? implode((string) $argument, array_map(self::stringify(...), array_filter($value, fn ($v) => ! is_array($v)))) : $value,
            'count' => is_array($value) ? count($value) : ($value === null ? 0 : 1),
            'first' => is_array($value) ? ($value === [] ? null : reset($value)) : $value,
            'last' => is_array($value) ? ($value === [] ? null : end($value)) : $value,
            'round' => is_numeric($value) ? round((float) $value, max(0, min(10, (int) $argument))) : $value,
            default => $value,
        };
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            default => (string) $value,
        };
    }
}
