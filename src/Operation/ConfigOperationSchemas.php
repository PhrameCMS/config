<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\Exception\ConfigException;

/**
 * @internal
 */
final class ConfigOperationSchemas
{
    public const string CONFIG_NAME_PATTERN = '^[a-z0-9_]+(\.[a-z0-9_]+)+$(?!\n)';

    /**
     * @return array<string, mixed>
     */
    public static function diffSchema(): array
    {
        $changeSchema = [
            'type' => 'object',
            'required' => ['name', 'before', 'after'],
            'properties' => [
                'name' => ['type' => 'string'],
                'before' => ['type' => ['object', 'null']],
                'after' => ['type' => ['object', 'null']],
            ],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'required' => ['created', 'updated', 'deleted'],
            'properties' => [
                'created' => [
                    'type' => 'array',
                    'items' => $changeSchema,
                ],
                'updated' => [
                    'type' => 'array',
                    'items' => $changeSchema,
                ],
                'deleted' => [
                    'type' => 'array',
                    'items' => $changeSchema,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalizeObject(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws ConfigException
     */
    public static function normalizeConfigMap(array $raw): array
    {
        $result = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name)) {
                throw new ConfigException(sprintf(
                    'Configuration map keys must be strings, got "%s".',
                    get_debug_type($name),
                ));
            }

            if (!is_array($value)) {
                throw new ConfigException(sprintf(
                    'Configuration "%s" must be an object/array, got "%s".',
                    $name,
                    get_debug_type($value),
                ));
            }

            $result[$name] = self::normalizeObject($value);
        }

        return $result;
    }
}
