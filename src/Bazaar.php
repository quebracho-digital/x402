<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * The `bazaar` extension of a 402: what a resource takes and gives back, so a facilitator's discovery
 * (CDP's Bazaar, /discovery/resources) can catalogue it and an agent can call it without reading docs.
 *
 *     $seller->http($price, extensions: fn (ServerRequestInterface $r): array => Bazaar::http(
 *         'POST',
 *         input: ['type' => 'object', 'properties' => ['url' => ['type' => 'string']], 'required' => ['url']],
 *         example: ['url' => 'https://example.com'],
 *         outputType: 'json',
 *     ));
 *
 * Each builder returns ['bazaar' => ['info' => …, 'schema' => …]], ready to merge with other extensions.
 * `info` is an example call; `schema` is a JSON Schema (draft 2020-12, no external references) that `info`
 * validates against, as the extension asks. An example that does not fit its schema, or a schema with a
 * `$ref`, falls back to the generic shape (an object body, `{}` as its example): a 402 whose `info` broke its
 * own `schema` would be rejected by the discovery that reads it, which is worse than saying less.
 */
final class Bazaar
{
    public const string KEY = 'bazaar';
    public const string DRAFT = 'https://json-schema.org/draft/2020-12/schema';
    /** The methods whose input is a body; the others take query parameters. */
    public const array BODY = ['POST', 'PUT', 'PATCH'];
    public const array QUERY = ['GET', 'HEAD', 'DELETE'];
    public const array BODY_TYPES = ['json', 'form-data', 'text'];

    private function __construct()
    {
    }

    /**
     * An HTTP resource.
     *
     * @param string  $method        the method the sale is called with (GET, POST…)
     * @param ?array  $input         JSON Schema of the body (POST, PUT, PATCH) or of the query parameters (others)
     * @param mixed   $example       an input that fits $input: the body, or the query parameters as an object
     * @param ?array  $output        JSON Schema of the answer
     * @param mixed   $outputExample an answer that fits $output
     * @param string  $bodyType      json, form-data or text
     * @param string  $outputType    json or text
     * @param ?string $outputFormat  what a text answer is written in (markdown, csv…)
     *
     * @return array{bazaar: array{info: array, schema: array}}
     */
    public static function http(
        string $method,
        ?array $input = null,
        mixed $example = null,
        ?array $output = null,
        mixed $outputExample = null,
        string $bodyType = 'json',
        string $outputType = 'json',
        ?string $outputFormat = null,
    ): array {
        $method = strtoupper($method);
        if (!\in_array($method, [...self::BODY, ...self::QUERY], true)) {
            throw new \InvalidArgumentException("Bazaar knows no HTTP method $method.");
        }
        if (!\in_array($bodyType, self::BODY_TYPES, true)) {
            throw new \InvalidArgumentException("Bazaar knows no body type $bodyType.");
        }
        $info = ['type' => 'http', 'method' => $method];
        $properties = ['type' => ['type' => 'string', 'const' => 'http'], 'method' => ['type' => 'string', 'enum' => [$method]]];
        $required = ['type', 'method'];
        $body = \in_array($method, self::BODY, true);
        if ($body) {
            // A body method always shows a body: an empty one, unless the seller's example says more.
            $empty = 'text' === $bodyType ? '' : new \stdClass();
            [$described, $example] = self::described($input, $example ?? $empty, 'text' === $bodyType ? ['type' => 'string'] : ['type' => 'object']);
            $info += ['bodyType' => $bodyType, 'body' => $example ?? $empty];
            $properties += ['bodyType' => ['type' => 'string', 'enum' => [$bodyType]], 'body' => $described];
            $required = [...$required, 'bodyType', 'body'];
        } else {
            [$described, $example] = self::described($input, $example, ['type' => 'object']);
        }
        if (!$body && null !== $example) {
            $info['queryParams'] = $example;
            $properties['queryParams'] = $described;
        } elseif (!$body && null !== $input) {
            // Parameters described, no example: the schema says what they are, info leaves them out.
            $properties['queryParams'] = $described;
        }

        return self::extension($info, $properties, $required, $output, $outputExample, $outputType, $outputFormat);
    }

    /**
     * An MCP tool.
     *
     * @param string  $tool          the name tools/call takes
     * @param array   $inputSchema   the tool's inputSchema, as tools/list gives it
     * @param ?string $description   what the tool does
     * @param mixed   $example       arguments that fit $inputSchema
     * @param ?string $transport     streamable-http (the default) or sse
     * @param ?array  $output        JSON Schema of the answer
     * @param mixed   $outputExample an answer that fits $output
     * @param string  $outputType    json or text
     *
     * @return array{bazaar: array{info: array, schema: array}}
     */
    public static function mcp(
        string $tool,
        array $inputSchema,
        ?string $description = null,
        mixed $example = null,
        ?string $transport = null,
        ?array $output = null,
        mixed $outputExample = null,
        string $outputType = 'json',
    ): array {
        if (null !== $transport && !\in_array($transport, ['streamable-http', 'sse'], true)) {
            throw new \InvalidArgumentException("Bazaar knows no MCP transport $transport.");
        }
        // The tool's schema is part of info, the example only when it fits it.
        $described = self::local($inputSchema) ?? ['type' => 'object'];
        if (!isset($described['type'])) {
            $described = ['type' => 'object'] + $described;
        }
        $example = null !== $example && self::fits($example, $described) ? self::shaped($example, $described) : null;
        $info = ['type' => 'mcp', 'toolName' => $tool, 'inputSchema' => $described];
        $properties = [
            'type' => ['type' => 'string', 'const' => 'mcp'],
            'toolName' => ['type' => 'string', 'enum' => [$tool]],
            'inputSchema' => ['type' => 'object'],
        ];
        $required = ['type', 'toolName', 'inputSchema'];
        foreach (['description' => $description, 'transport' => $transport] as $key => $value) {
            if (null !== $value) {
                $info[$key] = $value;
                $properties[$key] = ['type' => 'string'];
            }
        }
        if (null !== $example) {
            $info['example'] = $example;
            $properties['example'] = $described;
        }

        return self::extension($info, $properties, $required, $output, $outputExample, $outputType, null);
    }

    /**
     * Whether $value fits $schema: the JSON Schema keywords a seller's input schema uses (type, const, enum,
     * required, properties, additionalProperties, items, the bounds of numbers, strings and arrays, pattern,
     * allOf, anyOf, oneOf, not). A keyword it does not know is not checked; a `$ref` never fits.
     */
    public static function fits(mixed $value, array|bool|\stdClass $schema): bool
    {
        if ($schema instanceof \stdClass) {
            $schema = (array) $schema;
        }
        if (\is_bool($schema)) {
            return $schema;
        }
        if (isset($schema['$ref'])) {
            return false;
        }
        if (isset($schema['type']) && !self::typed($value, (array) $schema['type'])) {
            return false;
        }
        if (\array_key_exists('const', $schema) && !self::same($value, $schema['const'])) {
            return false;
        }
        if (isset($schema['enum']) && \is_array($schema['enum']) && [] === array_filter($schema['enum'], static fn (mixed $e): bool => self::same($value, $e))) {
            return false;
        }
        $allOf = $schema['allOf'] ?? [];
        if (!\is_array($allOf)) {
            return false;
        }
        foreach ($allOf as $part) {
            if (!self::fits($value, $part)) {
                return false;
            }
        }
        $anyOf = $schema['anyOf'] ?? [];
        if (!\is_array($anyOf)) {
            return false;
        }
        if (isset($schema['anyOf']) && [] === array_filter($anyOf, static fn (mixed $part): bool => self::fits($value, $part))) {
            return false;
        }
        $oneOf = $schema['oneOf'] ?? [];
        if (!\is_array($oneOf)) {
            return false;
        }
        if (isset($schema['oneOf']) && 1 !== \count(array_filter($oneOf, static fn (mixed $part): bool => self::fits($value, $part)))) {
            return false;
        }
        if (isset($schema['not']) && (\is_array($schema['not']) || \is_bool($schema['not']))) {
            if (self::fits($value, $schema['not'])) {
                return false;
            }
        } elseif (isset($schema['not'])) {
            return false;
        }
        if (\is_int($value) || \is_float($value)) {
            return self::number($value, $schema);
        }
        if (\is_string($value)) {
            return self::string($value, $schema);
        }
        if (\is_array($value) && array_is_list($value) && ([] !== $value || !self::object($schema))) {
            return self::list($value, $schema);
        }
        if (\is_array($value) || $value instanceof \stdClass) {
            return self::members((array) $value, $schema);
        }

        return true;
    }

    /**
     * The schema to publish for an input and the example that goes with it: the input's own when the
     * example fits it, the generic one otherwise.
     *
     * @return array{0: array, 1: mixed}
     */
    private static function described(?array $input, mixed $example, array $generic): array
    {
        if (null === $input) {
            return [$generic, null !== $example && self::fits($example, $generic) ? self::shaped($example, $generic) : null];
        }
        $input = self::local($input);
        if (null === $input || (null !== $example && !self::fits($example, $input))) {
            return [$generic, null];
        }

        return [$input, self::shaped($example, $input)];
    }

    /**
     * A seller's schema made to sit inside another: no `$schema` or `$id` of its own, and NULL when it
     * points anywhere with `$ref` (inside the bazaar schema a local pointer would point elsewhere).
     */
    private static function local(array $schema): ?array
    {
        foreach ($schema as $key => $value) {
            if ('$ref' === $key) {
                return null;
            }
            if ('$schema' === $key || '$id' === $key) {
                unset($schema[$key]);
            } elseif ([] === $value && \in_array($key, ['properties', 'patternProperties', '$defs', 'definitions'], true)) {
                // PHP's empty array would print as [], and these are objects in JSON Schema.
                $schema[$key] = new \stdClass();
            } elseif (\is_array($value)) {
                $inner = self::local($value);
                if (null === $inner) {
                    return null;
                }
                $schema[$key] = $inner;
            }
        }

        return $schema;
    }

    /**
     * @param list<string> $required
     *
     * @return array{bazaar: array{info: array, schema: array}}
     */
    private static function extension(array $info, array $properties, array $required, ?array $output, mixed $outputExample, string $outputType, ?string $outputFormat): array
    {
        if (!\in_array($outputType, ['json', 'text'], true)) {
            throw new \InvalidArgumentException("Bazaar knows no output type $outputType.");
        }
        $schema = [
            '$schema' => self::DRAFT,
            'type' => 'object',
            'properties' => ['input' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false]],
            'required' => ['input'],
        ];
        $answer = ['type' => $outputType];
        $described = ['type' => ['type' => 'string', 'enum' => [$outputType]]];
        if (null !== $outputFormat) {
            $answer['format'] = $outputFormat;
            $described['format'] = ['type' => 'string'];
        }
        $output = null !== $output ? self::local($output) : null;
        if (null !== $outputExample && (null === $output || self::fits($outputExample, $output))) {
            $answer['example'] = null !== $output ? self::shaped($outputExample, $output) : $outputExample;
            $described['example'] = $output ?? true;
        } elseif (null !== $output) {
            $described['example'] = $output;
        }
        $schema['properties']['output'] = ['type' => 'object', 'properties' => $described, 'required' => ['type']];

        return [self::KEY => ['info' => ['input' => $info, 'output' => $answer], 'schema' => $schema]];
    }

    /**
     * An example as JSON will print it: an empty PHP array the schema wants as an object becomes one.
     */
    private static function shaped(mixed $value, mixed $schema): mixed
    {
        $schema = $schema instanceof \stdClass ? (array) $schema : $schema;
        if (!\is_array($value) || !\is_array($schema)) {
            return $value;
        }
        if ([] === $value) {
            return self::object($schema) ? new \stdClass() : $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::shaped($item, $schema['items'] ?? true), $value);
        }
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($value as $name => $member) {
            $value[$name] = self::shaped($member, $properties[$name] ?? $schema['additionalProperties'] ?? true);
        }

        return $value;
    }

    /** @param list<string> $types */
    private static function typed(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $fits = match ($type) {
                'null' => null === $value,
                'boolean' => \is_bool($value),
                'string' => \is_string($value),
                'integer' => \is_int($value) || (\is_float($value) && floor($value) === $value),
                'number' => \is_int($value) || \is_float($value),
                'array' => \is_array($value) && array_is_list($value),
                'object' => $value instanceof \stdClass || (\is_array($value) && ([] === $value || !array_is_list($value))),
                default => false,
            };
            if ($fits) {
                return true;
            }
        }

        return false;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return json_encode($a) === json_encode($b);
    }

    private static function number(int|float $value, array $schema): bool
    {
        return !(isset($schema['minimum']) && $value < $schema['minimum'])
            && !(isset($schema['maximum']) && $value > $schema['maximum'])
            && !(isset($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum'])
            && !(isset($schema['exclusiveMaximum']) && $value >= $schema['exclusiveMaximum']);
    }

    private static function string(string $value, array $schema): bool
    {
        $length = mb_strlen($value);
        if ((isset($schema['minLength']) && $length < $schema['minLength']) || (isset($schema['maxLength']) && $length > $schema['maxLength'])) {
            return false;
        }

        if (!isset($schema['pattern'])) {
            return true;
        }
        $pattern = $schema['pattern'];
        if (!\is_string($pattern)) {
            return false;
        }
        // A control character as the delimiter: a seller's pattern, which is written for ECMA-262 and has none, can hold
        // any printable one, `\#` and `}` included. A pattern that does hold it is not valid JSON Schema text either.
        if (str_contains($pattern, "\x01")) {
            return false;
        }
        $result = @preg_match("\x01".$pattern."\x01u", $value);

        // Invalid regex returns false (warning suppressed), treat as 'does not match'
        return false !== $result && 1 === $result;
    }

    /** @param list<mixed> $value */
    private static function list(array $value, array $schema): bool
    {
        $count = \count($value);
        if ((isset($schema['minItems']) && $count < $schema['minItems']) || (isset($schema['maxItems']) && $count > $schema['maxItems'])) {
            return false;
        }
        if (isset($schema['items']) && (\is_array($schema['items']) || \is_bool($schema['items']))) {
            foreach ($value as $item) {
                if (!self::fits($item, $schema['items'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Whether an empty PHP array is better read as an object under this schema. */
    private static function object(array $schema): bool
    {
        return isset($schema['properties']) || isset($schema['required']) || \in_array('object', (array) ($schema['type'] ?? []), true);
    }

    private static function members(array $value, array $schema): bool
    {
        foreach ((array) ($schema['required'] ?? []) as $name) {
            // Skip required entries that are not valid property names (string or int)
            if (!\is_string($name) && !\is_int($name)) {
                continue;
            }
            if (!\array_key_exists($name, $value)) {
                return false;
            }
        }
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($value as $name => $member) {
            if (\array_key_exists($name, $properties)) {
                if (!self::fits($member, $properties[$name])) {
                    return false;
                }
            } elseif (\array_key_exists('additionalProperties', $schema) && !self::fits($member, $schema['additionalProperties'])) {
                return false;
            }
        }

        return true;
    }
}
