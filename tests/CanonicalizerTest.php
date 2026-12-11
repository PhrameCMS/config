<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Exception\ConfigException;
use stdClass;

final class CanonicalizerTest extends TestCase
{
    public function testCanonicalizeSortsAssociativeKeysRecursivelyWhilePreservingListOrder(): void
    {
        $input = [
            'z_last' => 'value',
            'a_first' => [
                'nested_z' => 1,
                'nested_a' => 2,
                'items' => [
                    ['z' => 10, 'a' => 20],
                    ['y' => 30, 'b' => 40],
                    'third',
                    'first',
                ],
            ],
            'm_list' => [3, 1, 2],
        ];

        $canonical = Canonicalizer::canonicalize($input);

        self::assertSame(['a_first', 'm_list', 'z_last'], array_keys($canonical));
        self::assertIsArray($canonical['a_first']);
        self::assertSame(['items', 'nested_a', 'nested_z'], array_keys($canonical['a_first']));
        self::assertSame([3, 1, 2], $canonical['m_list']);

        $items = $canonical['a_first']['items'];
        self::assertIsArray($items);
        self::assertCount(4, $items);
        self::assertIsArray($items[0]);
        self::assertIsArray($items[1]);
        self::assertSame(['a', 'z'], array_keys($items[0]));
        self::assertSame(['b', 'y'], array_keys($items[1]));
        self::assertSame('third', $items[2]);
        self::assertSame('first', $items[3]);
    }

    public function testCanonicalizeObjectHandlesEmptyAndNestedArrays(): void
    {
        self::assertSame([], Canonicalizer::canonicalizeObject([]));

        $canonical = Canonicalizer::canonicalizeObject([
            'zebra' => ['b' => 1, 'a' => 2],
            'alpha' => [3, 2, 1],
        ]);

        self::assertSame(['alpha', 'zebra'], array_keys($canonical));
        self::assertSame([3, 2, 1], $canonical['alpha']);
        self::assertIsArray($canonical['zebra']);
        self::assertSame(['a', 'b'], array_keys($canonical['zebra']));
    }

    public function testEncodeProducesDeterministicPrettyJsonWithLfAndTrailingNewline(): void
    {
        $first = [
            'site' => [
                'slogan' => 'Hello / World — ÆØÅ',
                'name' => 'PhrameCMS',
            ],
            'features' => ['media', 'api', 'auth'],
        ];

        $second = [
            'features' => ['media', 'api', 'auth'],
            'site' => [
                'name' => 'PhrameCMS',
                'slogan' => 'Hello / World — ÆØÅ',
            ],
        ];

        $json1 = Canonicalizer::encode($first);
        $json2 = Canonicalizer::encode($second);

        self::assertSame($json1, $json2);
        self::assertStringNotContainsString("\r\n", $json1);
        self::assertStringEndsWith("\n", $json1);
        self::assertStringNotContainsString('\/', $json1);
        self::assertStringContainsString('ÆØÅ', $json1);
        self::assertSame(
            "{\n    \"features\": [\n        \"media\",\n        \"api\",\n        \"auth\"\n    ],\n    \"site\": {\n        \"name\": \"PhrameCMS\",\n        \"slogan\": \"Hello / World — ÆØÅ\"\n    }\n}\n",
            $json1,
        );
    }

    public function testEncodeEmptyArrayProducesEmptyJsonObjectWithTrailingNewline(): void
    {
        self::assertSame("{}\n", Canonicalizer::encode([]));
        self::assertSame([], Canonicalizer::decode("{}\n"));
    }

    public function testHashIsDeterministicAcrossKeyOrderingsAndSensitiveToListOrder(): void
    {
        $configA = [
            'b' => ['y' => 1, 'x' => 2],
            'a' => ['items' => ['first', 'second']],
        ];

        $configB = [
            'a' => ['items' => ['first', 'second']],
            'b' => ['x' => 2, 'y' => 1],
        ];

        $configDifferentListOrder = [
            'a' => ['items' => ['second', 'first']],
            'b' => ['x' => 2, 'y' => 1],
        ];

        $hashA = Canonicalizer::hash($configA);
        $hashB = Canonicalizer::hash($configB);
        $hashDifferent = Canonicalizer::hash($configDifferentListOrder);

        self::assertSame(64, strlen($hashA));
        self::assertSame($hashA, $hashB);
        self::assertNotSame($hashA, $hashDifferent);
        self::assertSame(hash('sha256', Canonicalizer::encode($configA)), $hashA);
    }

    public function testDecodeCanonicalizesDecodedObject(): void
    {
        $decoded = Canonicalizer::decode('{"z": 1, "a": {"d": 4, "b": 2}, "list": [2, 1]}');

        self::assertSame(['a', 'list', 'z'], array_keys($decoded));
        self::assertIsArray($decoded['a']);
        self::assertSame(['b', 'd'], array_keys($decoded['a']));
        self::assertSame([2, 1], $decoded['list']);
    }

    public function testDecodeThrowsConfigExceptionOnInvalidJson(): void
    {
        $this->expectException(ConfigException::class);
        Canonicalizer::decode('{invalid');
    }

    public function testDecodeThrowsConfigExceptionOnScalarJson(): void
    {
        $this->expectException(ConfigException::class);
        Canonicalizer::decode('"just a string"');
    }

    public function testEncodeThrowsConfigExceptionOnNonFiniteFloat(): void
    {
        $this->expectException(ConfigException::class);
        Canonicalizer::encode(['bad' => INF]);
    }

    public function testEncodeWithSchemaPreservesEmptyObjectsAndKeepsEmptyArrays(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'settings' => ['type' => 'object'],
                'constraints' => ['type' => 'object'],
                'nullableObject' => ['type' => ['object', 'null']],
                'permissions' => ['type' => 'array'],
                'nullableArray' => ['type' => ['array', 'null']],
                'defaultValue' => ['type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']],
                'nested' => [
                    'type' => 'object',
                    'properties' => [
                        'deepMap' => ['type' => 'object'],
                        'deepList' => ['type' => 'array'],
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'meta' => ['type' => 'object'],
                            'tags' => ['type' => 'array'],
                        ],
                    ],
                ],
            ],
        ];

        $data = [
            'settings' => [],
            'constraints' => [],
            'nullableObject' => [],
            'permissions' => [],
            'nullableArray' => [],
            'defaultValue' => [],
            'unknown' => [],
            'nested' => [
                'z_key' => 'last',
                'a_key' => 'first',
                'deepMap' => [],
                'deepList' => [],
            ],
            'items' => [
                [
                    'z_item' => 1,
                    'a_item' => 2,
                    'meta' => [],
                    'tags' => [],
                ],
            ],
        ];

        $json = Canonicalizer::encode($data, $schema);
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        self::assertInstanceOf(stdClass::class, $decoded->settings);
        self::assertSame([], get_object_vars($decoded->settings));
        self::assertInstanceOf(stdClass::class, $decoded->constraints);
        self::assertSame([], get_object_vars($decoded->constraints));
        self::assertInstanceOf(stdClass::class, $decoded->nullableObject);
        self::assertSame([], get_object_vars($decoded->nullableObject));
        self::assertSame([], $decoded->permissions);
        self::assertSame([], $decoded->nullableArray);
        self::assertSame([], $decoded->defaultValue);
        self::assertSame([], $decoded->unknown);
        self::assertInstanceOf(stdClass::class, $decoded->nested);
        self::assertSame(['a_key', 'deepList', 'deepMap', 'z_key'], array_keys(get_object_vars($decoded->nested)));
        self::assertInstanceOf(stdClass::class, $decoded->nested->deepMap);
        self::assertSame([], $decoded->nested->deepList);
        self::assertIsArray($decoded->items);
        self::assertCount(1, $decoded->items);
        self::assertInstanceOf(stdClass::class, $decoded->items[0]);
        self::assertSame(['a_item', 'meta', 'tags', 'z_item'], array_keys(get_object_vars($decoded->items[0])));
        self::assertInstanceOf(stdClass::class, $decoded->items[0]->meta);
        self::assertSame([], $decoded->items[0]->tags);

        // Null value for ['object', 'null'] remains null
        $withNull = Canonicalizer::encode(['nullableObject' => null], $schema);
        self::assertStringContainsString('"nullableObject": null', $withNull);

        // Schema-guided hash matches sha256 of schema-guided encode and differs from schemaless hash
        self::assertSame(hash('sha256', $json), Canonicalizer::hash($data, $schema));
        self::assertNotSame(Canonicalizer::hash($data), Canonicalizer::hash($data, $schema));
    }

    public function testEncodeRootAndUnmatchedBehavior(): void
    {
        self::assertSame("{}\n", Canonicalizer::encode([], ['type' => 'object']));
        self::assertSame("{}\n", Canonicalizer::encode([], ['type' => ['array', 'object']]));
        self::assertSame("[]\n", Canonicalizer::encode([], ['type' => 'array']));
        self::assertSame("{}\n", Canonicalizer::encode([], null));
        self::assertSame("{\n    \"0\": \"a\",\n    \"1\": \"b\"\n}\n", Canonicalizer::encode([1 => 'b', 0 => 'a']));
        self::assertSame("{\n    \"nested\": []\n}\n", Canonicalizer::encode(['nested' => []], null));
    }

    public function testEncodeSupportsAdditionalPropertiesPatternPropertiesNumericKeysAndJsonPointerRefs(): void
    {
        $schema = [
            '$defs' => [
                'a/b~c' => [
                    'type' => 'object',
                    'properties' => [
                        'leaf' => ['type' => 'object'],
                    ],
                ],
                'Base' => [
                    'type' => 'object',
                    'properties' => [
                        'baseMap' => ['type' => 'object'],
                    ],
                ],
                'Cycle' => [
                    '$ref' => '#/$defs/Cycle',
                ],
                'Scalar' => 'not-a-schema',
            ],
            'definitions' => [
                'Legacy' => [
                    'type' => 'object',
                    'properties' => [
                        'oldMap' => ['type' => 'object'],
                    ],
                ],
            ],
            'type' => 'object',
            'properties' => [
                'knownArray' => ['type' => 'array'],
                'blocked' => false,
                'escaped' => ['$ref' => '#/$defs/a~1b~0c'],
                'extended' => [
                    '$ref' => '#/$defs/Base',
                    'properties' => [
                        'extraMap' => ['type' => 'object'],
                    ],
                ],
                'legacy' => ['$ref' => '#/definitions/Legacy'],
                'cyclic' => ['$ref' => '#/$defs/Cycle'],
                'missingRef' => ['$ref' => '#/$defs/DoesNotExist'],
                'scalarRef' => ['$ref' => '#/$defs/Scalar'],
                'externalRef' => ['$ref' => 'https://example.com/schema.json'],
                'numericMap' => ['type' => 'object'],
            ],
            'patternProperties' => [
                '^ignored_' => false,
                '^/api/' => ['type' => 'array'],
                '^\/v\d+\/' => ['type' => 'object'],
            ],
            'additionalProperties' => [
                'type' => 'object',
                'properties' => [
                    'inner' => ['type' => 'object'],
                ],
            ],
        ];

        $json = Canonicalizer::encode([
            'knownArray' => [],
            'blocked' => [],
            'escaped' => ['leaf' => []],
            'extended' => ['baseMap' => [], 'extraMap' => []],
            'legacy' => ['oldMap' => []],
            'cyclic' => [],
            'missingRef' => [],
            'scalarRef' => [],
            'externalRef' => [],
            'numericMap' => [1 => 'b', 0 => 'a'],
            '/api/users' => [],
            '/v1/items' => [],
            'ignored_key' => [],
            'dynamic' => ['inner' => []],
            'emptyDynamic' => [],
        ], $schema);

        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        self::assertSame([], $decoded->knownArray);
        self::assertSame([], $decoded->blocked);
        self::assertInstanceOf(stdClass::class, $decoded->escaped);
        self::assertInstanceOf(stdClass::class, $decoded->escaped->leaf);
        self::assertInstanceOf(stdClass::class, $decoded->extended);
        self::assertInstanceOf(stdClass::class, $decoded->extended->baseMap);
        self::assertInstanceOf(stdClass::class, $decoded->extended->extraMap);
        self::assertInstanceOf(stdClass::class, $decoded->legacy);
        self::assertInstanceOf(stdClass::class, $decoded->legacy->oldMap);
        self::assertSame([], $decoded->cyclic);
        self::assertSame([], $decoded->missingRef);
        self::assertSame([], $decoded->scalarRef);
        self::assertSame([], $decoded->externalRef);
        self::assertInstanceOf(stdClass::class, $decoded->numericMap);
        self::assertSame(['0' => 'a', '1' => 'b'], get_object_vars($decoded->numericMap));
        self::assertSame([], $decoded->{'/api/users'});
        self::assertInstanceOf(stdClass::class, $decoded->{'/v1/items'});
        self::assertSame([], $decoded->ignored_key);
        self::assertInstanceOf(stdClass::class, $decoded->dynamic);
        self::assertInstanceOf(stdClass::class, $decoded->dynamic->inner);
        self::assertInstanceOf(stdClass::class, $decoded->emptyDynamic);

        // Boolean additionalProperties (true / false) does not force unknown empty arrays into objects
        $boolAdditional = Canonicalizer::encode(['x' => []], [
            'type' => 'object',
            'additionalProperties' => false,
        ]);
        self::assertStringContainsString('"x": []', $boolAdditional);

        // Root '#' self-referential JSON Pointer resolves recursively
        $recursiveRootSchema = [
            'type' => 'object',
            'properties' => [
                'meta' => ['type' => 'object'],
                'child' => ['$ref' => '#'],
            ],
        ];
        $recursiveJson = Canonicalizer::encode([
            'meta' => [],
            'child' => ['meta' => []],
        ], $recursiveRootSchema);
        $recursiveDecoded = json_decode($recursiveJson, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $recursiveDecoded);
        self::assertInstanceOf(stdClass::class, $recursiveDecoded->meta);
        self::assertInstanceOf(stdClass::class, $recursiveDecoded->child);
        self::assertInstanceOf(stdClass::class, $recursiveDecoded->child->meta);
    }

    public function testEncodeWithSchemasKeepsIndependentRootsForTiedSchemas(): void
    {
        $schemaA = [
            '$defs' => [
                'Shared' => ['type' => 'object'],
            ],
            'type' => 'object',
            'properties' => [
                'a' => ['$ref' => '#/$defs/Shared'],
            ],
        ];

        $schemaB = [
            '$defs' => [
                'Shared' => ['type' => 'array'],
            ],
            'type' => 'object',
            'properties' => [
                'b' => ['$ref' => '#/$defs/Shared'],
            ],
        ];

        $data = ['a' => [], 'b' => []];
        $json = Canonicalizer::encodeWithSchemas($data, [$schemaA, $schemaB]);
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        self::assertInstanceOf(stdClass::class, $decoded->a);
        self::assertSame([], $decoded->b);
        self::assertSame(hash('sha256', $json), Canonicalizer::hashWithSchemas($data, [$schemaA, $schemaB]));
    }

    public function testEncodePreservesNumericKeyedObjectMapsAfterCanonicalization(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'numericMap' => ['type' => 'object'],
                'nullableNumericMap' => ['type' => ['object', 'null']],
                'nestedNumericObjMap' => [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'object'],
                ],
                'typedArray' => ['type' => 'array'],
                'unionArrayOrObject' => ['type' => ['object', 'array']],
            ],
        ];

        $raw = [
            'numericMap' => [1 => 'b', 0 => 'a'],
            'nullableNumericMap' => [1 => 'b', 0 => 'a'],
            'nestedNumericObjMap' => [1 => [], 0 => []],
            'typedArray' => [1 => 'b', 0 => 'a'],
            'unionArrayOrObject' => [1 => 'b', 0 => 'a'],
        ];
        $canonical = Canonicalizer::canonicalizeObject($raw);

        $jsonFromRaw = Canonicalizer::encode($raw, $schema);
        $jsonFromCanonical = Canonicalizer::encode($canonical, $schema);

        self::assertSame($jsonFromRaw, $jsonFromCanonical);
        self::assertStringContainsString("\"numericMap\": {\n        \"0\": \"a\",\n        \"1\": \"b\"\n    }", $jsonFromCanonical);
        self::assertStringContainsString("\"nullableNumericMap\": {\n        \"0\": \"a\",\n        \"1\": \"b\"\n    }", $jsonFromCanonical);
        self::assertStringContainsString("\"nestedNumericObjMap\": {\n        \"0\": {},\n        \"1\": {}\n    }", $jsonFromCanonical);
        self::assertStringContainsString("\"typedArray\": [\n        \"a\",\n        \"b\"\n    ]", $jsonFromCanonical);
        self::assertStringContainsString("\"unionArrayOrObject\": [\n        \"a\",\n        \"b\"\n    ]", $jsonFromCanonical);

        // Direct sequential 0-indexed list inputs also honor object vs array schema expectations
        $directSequential = Canonicalizer::encode([
            'numericMap' => [0 => 'a', 1 => 'b'],
            'nestedNumericObjMap' => [0 => [], 1 => []],
            'typedArray' => ['a', 'b'],
            'unionArrayOrObject' => [0 => 'a', 1 => 'b'],
        ], $schema);
        self::assertStringContainsString("\"numericMap\": {\n        \"0\": \"a\",\n        \"1\": \"b\"\n    }", $directSequential);
        self::assertStringContainsString("\"nestedNumericObjMap\": {\n        \"0\": {},\n        \"1\": {}\n    }", $directSequential);
        self::assertStringContainsString("\"typedArray\": [\n        \"a\",\n        \"b\"\n    ]", $directSequential);
        self::assertStringContainsString("\"unionArrayOrObject\": [\n        \"a\",\n        \"b\"\n    ]", $directSequential);

        // Unmatched / null schema preserves JSON array encoding for lists and non-root sorted numeric keys
        self::assertSame("[\n    \"a\",\n    \"b\"\n]\n", Canonicalizer::encode(['a', 'b']));
        self::assertSame("[\n    \"a\",\n    \"b\"\n]\n", Canonicalizer::encode([0 => 'a', 1 => 'b']));
        self::assertSame(
            "{\n    \"unmatched\": [\n        \"a\",\n        \"b\"\n    ]\n}\n",
            Canonicalizer::encode(['unmatched' => [1 => 'b', 0 => 'a']]),
        );
        self::assertSame(
            "{\n    \"unmatched\": [\n        \"a\",\n        \"b\"\n    ]\n}\n",
            Canonicalizer::encode(['unmatched' => [0 => 'a', 1 => 'b']]),
        );
    }

    public function testEncodePatternPropertiesWithoutAdditionalPropertiesMasking(): void
    {
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^/v[0-9]+/items$' => ['type' => 'object'],
                '^\/v\d+\/cfg$' => ['type' => 'object'],
                '^\d+$' => ['type' => 'object'],
                '^\\\\/foo$' => ['type' => 'object'],
                '^\p{L}+$' => ['type' => 'object'],
            ],
        ];

        $json = Canonicalizer::encode([
            '/v1/items' => [],
            '/v1/items/extra' => [],
            'prefix/v1/items' => [],
            '/v2/cfg' => [],
            '/v2/cfg/extra' => [],
            '123' => [],
            '123a' => [],
            '\\/foo' => [],
            'åäö' => [],
        ], $schema);

        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        self::assertInstanceOf(stdClass::class, $decoded->{'/v1/items'});
        self::assertSame([], $decoded->{'/v1/items/extra'});
        self::assertSame([], $decoded->{'prefix/v1/items'});
        self::assertInstanceOf(stdClass::class, $decoded->{'/v2/cfg'});
        self::assertSame([], $decoded->{'/v2/cfg/extra'});
        self::assertInstanceOf(stdClass::class, $decoded->{'123'});
        self::assertSame([], $decoded->{'123a'});
        self::assertInstanceOf(stdClass::class, $decoded->{'\\/foo'});
        self::assertInstanceOf(stdClass::class, $decoded->{'åäö'});
    }

    public function testPatternPropertiesDollarAnchorDoesNotMatchTrailingNewline(): void
    {
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^item_[a-z]+$' => ['type' => 'object'],
            ],
        ];

        $json = Canonicalizer::encode([
            'item_ok' => [],
            "item_ok\n" => [],
            "item_ok\r\n" => [],
        ], $schema);

        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        self::assertInstanceOf(stdClass::class, $decoded->item_ok);
        self::assertSame([], $decoded->{"item_ok\n"});
        self::assertSame([], $decoded->{"item_ok\r\n"});
    }
}
