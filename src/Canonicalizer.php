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
     *
     * @throws ConfigException
     */
    public static function encode(array $data): string
    {
        $canonical = self::canonicalize($data);
        $payload = $canonical === [] ? (object) [] : $canonical;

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
     *
     * @throws ConfigException
     */
    public static function hash(array $data): string
    {
        return hash('sha256', self::encode($data));
    }
}
