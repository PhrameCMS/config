<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Exception\ConfigException;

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
}
