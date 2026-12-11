<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use JsonException;
use PhrameCms\Config\Exception\ConfigException;

final class Canonicalizer
{
    private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * Recursively sorts associative array keys while preserving list order.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function canonicalize(array $data): array
    {
        if (array_is_list($data)) {
            $result = [];
            foreach ($data as $item) {
                $result[] = is_array($item) ? self::canonicalize($item) : $item;
            }

            return $result;
        }

        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = is_array($value) ? self::canonicalize($value) : $value;
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Recursively sorts a configuration object's associative keys while preserving list order.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function canonicalizeObject(array $data): array
    {
        if ($data === []) {
            return [];
        }

        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = is_array($value) ? self::canonicalize($value) : $value;
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Encodes data as canonical pretty-printed JSON with LF line endings and a trailing newline.
     *
     * @param array<mixed> $data
     * @param array<string, mixed>|null $schema
     *
     * @throws ConfigException
     */
    public static function encode(array $data, ?array $schema = null): string
    {
        return self::encodeWithSchemas($data, $schema === null ? [] : [$schema]);
    }

    /**
     * Encodes data using a list of matching JSON Schemas (preserving each schema's root for local $ref resolution).
     *
     * @param array<mixed> $data
     * @param list<array<string, mixed>> $schemas
     *
     * @throws ConfigException
     */
    public static function encodeWithSchemas(array $data, array $schemas): string
    {
        $schemaNodes = [];
        foreach ($schemas as $schema) {
            $schemaNodes[] = ['schema' => $schema, 'root' => $schema];
        }

        $payload = self::normalizeValue($data, $schemaNodes, isRoot: true);

        try {
            $json = json_encode($payload, self::JSON_FLAGS);
        } catch (JsonException $e) {
            throw new ConfigException(
                sprintf('Failed to encode canonical configuration JSON: %s', $e->getMessage()),
                0,
                $e,
            );
        }

        return $json . "\n";
    }

    /**
     * Decodes a JSON configuration object into a canonicalized associative array.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException
     */
    public static function decode(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ConfigException(
                sprintf('Failed to decode configuration JSON: %s', $e->getMessage()),
                0,
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new ConfigException(sprintf(
                'Configuration JSON must decode to an object/array, got "%s".',
                get_debug_type($decoded),
            ));
        }

        $normalized = [];
        foreach ($decoded as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return self::canonicalizeObject($normalized);
    }

    /**
     * Computes a deterministic SHA-256 hex digest of the canonical JSON representation.
     *
     * @param array<mixed> $data
     * @param array<string, mixed>|null $schema
     *
     * @throws ConfigException
     */
    public static function hash(array $data, ?array $schema = null): string
    {
        return hash('sha256', self::encode($data, $schema));
    }

    /**
     * Computes a deterministic SHA-256 hex digest using a list of matching JSON Schemas.
     *
     * @param array<mixed> $data
     * @param list<array<string, mixed>> $schemas
     *
     * @throws ConfigException
     */
    public static function hashWithSchemas(array $data, array $schemas): string
    {
        return hash('sha256', self::encodeWithSchemas($data, $schemas));
    }

    /**
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $schemaNodes
     */
    private static function normalizeValue(mixed $value, array $schemaNodes, bool $isRoot): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $resolvedNodes = self::resolveSchemaNodes($schemaNodes);
        [$expectsObject, $allowsArray] = self::inspectTypeExpectations($resolvedNodes);

        if ($value === []) {
            if ($isRoot) {
                return ($allowsArray && !$expectsObject) ? [] : (object) [];
            }

            return ($expectsObject && !$allowsArray) ? (object) [] : [];
        }

        if (array_is_list($value) && !($expectsObject && !$allowsArray)) {
            $itemSchemas = self::itemSchemaNodes($resolvedNodes);
            $result = [];
            foreach ($value as $item) {
                $result[] = self::normalizeValue($item, $itemSchemas, isRoot: false);
            }

            return $result;
        }

        $result = [];
        foreach ($value as $key => $childValue) {
            $childSchemas = self::propertySchemaNodes((string) $key, $resolvedNodes);
            $result[$key] = self::normalizeValue($childValue, $childSchemas, isRoot: false);
        }

        ksort($result, SORT_STRING);

        if (array_is_list($result) && ($isRoot || ($expectsObject && !$allowsArray))) {
            return (object) $result;
        }

        return $result;
    }

    /**
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $schemaNodes
     *
     * @return list<array{schema: array<string, mixed>, root: array<string, mixed>}>
     */
    private static function resolveSchemaNodes(array $schemaNodes): array
    {
        $resolved = [];
        foreach ($schemaNodes as $node) {
            self::expandSchemaNode($node['schema'], $node['root'], [], $resolved);
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $root
     * @param array<string, true> $visitedRefs
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $resolved
     */
    private static function expandSchemaNode(array $schema, array $root, array $visitedRefs, array &$resolved): void
    {
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref)) {
            $resolved[] = ['schema' => $schema, 'root' => $root];

            return;
        }

        $withoutRef = $schema;
        unset($withoutRef['$ref']);
        $resolved[] = ['schema' => $withoutRef, 'root' => $root];

        if (isset($visitedRefs[$ref])) {
            return;
        }

        $target = self::resolveJsonPointer($root, $ref);
        if ($target === null) {
            return;
        }

        $visitedRefs[$ref] = true;
        self::expandSchemaNode($target, $root, $visitedRefs, $resolved);
    }

    /**
     * @param array<string, mixed> $root
     *
     * @return array<string, mixed>|null
     */
    private static function resolveJsonPointer(array $root, string $pointer): ?array
    {
        if ($pointer === '#') {
            return $root;
        }

        if (!str_starts_with($pointer, '#/')) {
            return null;
        }

        $segments = explode('/', substr($pointer, 2));
        $current = $root;

        foreach ($segments as $segment) {
            $decodedSegment = strtr($segment, ['~1' => '/', '~0' => '~']);
            if (!array_key_exists($decodedSegment, $current)) {
                return null;
            }

            $next = $current[$decodedSegment];
            if (!is_array($next)) {
                return null;
            }

            $current = $next;
        }

        /** @var array<string, mixed> $current */
        return $current;
    }

    /**
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $resolvedNodes
     *
     * @return array{bool, bool}
     */
    private static function inspectTypeExpectations(array $resolvedNodes): array
    {
        $expectsObject = false;
        $allowsArray = false;

        foreach ($resolvedNodes as $node) {
            $typeSpec = $node['schema']['type'] ?? null;

            if (is_string($typeSpec)) {
                if ($typeSpec === 'object') {
                    $expectsObject = true;
                } elseif ($typeSpec === 'array') {
                    $allowsArray = true;
                }
            } elseif (is_array($typeSpec)) {
                if (in_array('object', $typeSpec, true)) {
                    $expectsObject = true;
                }

                if (in_array('array', $typeSpec, true)) {
                    $allowsArray = true;
                }
            }
        }

        return [$expectsObject, $allowsArray];
    }

    /**
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $resolvedNodes
     *
     * @return list<array{schema: array<string, mixed>, root: array<string, mixed>}>
     */
    private static function itemSchemaNodes(array $resolvedNodes): array
    {
        $children = [];
        foreach ($resolvedNodes as $node) {
            $items = $node['schema']['items'] ?? null;
            if (is_array($items)) {
                /** @var array<string, mixed> $items */
                $children[] = ['schema' => $items, 'root' => $node['root']];
            }
        }

        return $children;
    }

    /**
     * @param list<array{schema: array<string, mixed>, root: array<string, mixed>}> $resolvedNodes
     *
     * @return list<array{schema: array<string, mixed>, root: array<string, mixed>}>
     */
    private static function propertySchemaNodes(string $key, array $resolvedNodes): array
    {
        $children = [];

        foreach ($resolvedNodes as $node) {
            $schema = $node['schema'];
            $root = $node['root'];
            $matchedSpecific = false;

            if (isset($schema['properties']) && is_array($schema['properties']) && array_key_exists($key, $schema['properties'])) {
                $matchedSpecific = true;
                $propertySchema = $schema['properties'][$key];
                if (is_array($propertySchema)) {
                    /** @var array<string, mixed> $propertySchema */
                    $children[] = ['schema' => $propertySchema, 'root' => $root];
                }
            }

            if (isset($schema['patternProperties']) && is_array($schema['patternProperties'])) {
                foreach ($schema['patternProperties'] as $pattern => $patternSchema) {
                    $regex = self::compilePattern((string) $pattern);
                    if (@preg_match($regex, $key) === 1) {
                        $matchedSpecific = true;
                        if (is_array($patternSchema)) {
                            /** @var array<string, mixed> $patternSchema */
                            $children[] = ['schema' => $patternSchema, 'root' => $root];
                        }
                    }
                }
            }

            if (!$matchedSpecific && isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
                /** @var array<string, mixed> $additionalSchema */
                $additionalSchema = $schema['additionalProperties'];
                $children[] = ['schema' => $additionalSchema, 'root' => $root];
            }
        }

        return $children;
    }

    private static function compilePattern(string $pattern): string
    {
        $escaped = '';
        $length = strlen($pattern);
        $escaping = false;

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($escaping) {
                $escaped .= $char;
                $escaping = false;
                continue;
            }

            if ($char === '\\') {
                $escaped .= $char;
                $escaping = true;
                continue;
            }

            if ($char === '/') {
                $escaped .= '\\/';
                continue;
            }

            $escaped .= $char;
        }

        return '/' . $escaped . '/uD';
    }
}
