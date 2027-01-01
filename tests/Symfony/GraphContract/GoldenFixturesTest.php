<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphContract;

use Google\Protobuf\Internal\Message;
use Kadupul\Graph\Rpc\V1\AccessContext;
use Kadupul\Graph\Rpc\V1\ListResourcesResponse;
use Kadupul\Graph\Rpc\V1\Resource;
use Kadupul\Graph\Rpc\V1\Value;
use Kadupul\Graph\Rpc\V1\ValueList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The generated PHP classes decode the bytes that the Rust crate
 * kadupul-graph-conformance decodes, to the same hand-written values.
 */
final class GoldenFixturesTest extends TestCase
{
    private const string DIRECTORY = __DIR__ . '/../../../graphd/fixtures/golden';

    /** @return iterable<string, array{string, class-string<Message>, string}> */
    public static function fixtures(): iterable
    {
        yield 'values' => ['values', ValueList::class, 'valueList'];
        yield 'resource' => ['resource', Resource::class, 'resource'];
        yield 'access_context' => ['access_context', AccessContext::class, 'accessContext'];
        yield 'list_resources_response' => ['list_resources_response', ListResourcesResponse::class, 'listResourcesResponse'];
    }

    /** @param class-string<Message> $class */
    #[DataProvider('fixtures')]
    public function testDecodesToTheHandWrittenValues(string $name, string $class, string $render): void
    {
        $bytes = self::bytes($name);
        $message = new $class();
        $message->mergeFromString($bytes);

        self::assertSame(self::sorted(self::expected($name)), self::sorted((new \ReflectionMethod(CanonicalJson::class, $render))->invoke(null, $message)));
        self::assertSame(bin2hex($bytes), bin2hex($message->serializeToString()), 'PHP re-encodes the same bytes');
    }

    public function testEveryFixtureInTheManifestIsCovered(): void
    {
        $manifest = json_decode((string) file_get_contents(self::DIRECTORY . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $covered = array_keys(iterator_to_array(self::fixtures()));
        sort($covered);
        self::assertIsArray($manifest);
        $listed = array_keys($manifest);
        sort($listed);

        self::assertSame($listed, $covered);
    }

    public function testEveryUint64ComesBackAsAnUnsignedDecimalString(): void
    {
        $list = new ValueList();
        $list->mergeFromString(self::bytes('values'));
        $strings = [];
        foreach ($list->getValues() as $value) {
            if ($value->getKind() === 'uint_value') {
                $strings[] = CanonicalJson::unsigned($value->getUintValue());
            }
        }

        self::assertSame(['0', '9007199254740993', '9223372036854775808', '18446744073709551615', '9223372036854775807'], $strings);
    }

    /** Why the conversion is needed: the raw getter is signed above 2^63-1. */
    public function testTheRawGetterIsNegativeAboveTheSignedRange(): void
    {
        $list = new ValueList();
        $list->mergeFromString(self::bytes('values'));
        $raw = $list->getValues()[3]->getUintValue();

        self::assertSame(-1, (int) $raw);
        self::assertNotSame('18446744073709551615', (string) $raw);
    }

    /**
     * Writing has the opposite hazard: the runtime silently caps a decimal
     * string above 2^63-1 instead of refusing it. A client that sends a
     * uint64 must pass the signed integer with the same 64 bits.
     */
    public function testSettingALargeDecimalStringLosesTheValue(): void
    {
        $value = new Value();
        $value->setUintValue('18446744073709551615');

        self::assertSame((string) PHP_INT_MAX, (string) $value->getUintValue());
    }

    public function testADifferentValueFailsTheComparison(): void
    {
        $list = new ValueList();
        $list->mergeFromString(self::bytes('values'));
        $list->getValues()[3]->setUintValue(-2);

        self::assertNotSame(self::sorted(self::expected('values')), self::sorted(CanonicalJson::valueList($list)));
    }

    private static function bytes(string $name): string
    {
        $bytes = file_get_contents(self::DIRECTORY . "/$name.binpb");
        self::assertIsString($bytes);

        return $bytes;
    }

    /** @return array<array-key, mixed> */
    private static function expected(string $name): array
    {
        $expected = json_decode((string) file_get_contents(self::DIRECTORY . "/$name.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);

        return $expected;
    }

    /** Object member order is not significant; list order is. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
