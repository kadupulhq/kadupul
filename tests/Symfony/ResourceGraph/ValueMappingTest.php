<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\ValueMapping;

use Kadupul\Graph\Rpc\V1\Value;
use Kadupul\Graph\Rpc\V1\ValueList;
use Kadupul\ResourceGraph\Domain\GraphTime;
use Kadupul\ResourceGraph\Domain\PropertyValue;
use Kadupul\ResourceGraph\Domain\UnsignedDecimal;
use Kadupul\ResourceGraph\Domain\ValueType;
use Kadupul\ResourceGraph\Infrastructure\Grpc\ValueMapper;

/** The value as it arrives: serialized, then parsed by the protobuf runtime. */
function received(Value $value): PropertyValue
{
    $parsed = new Value();
    $parsed->mergeFromString($value->serializeToString());

    return ValueMapper::map($parsed);
}

// The runtime cannot be given a uint64 above 2^63-1 as a string, so the large
// ones are built from their two's complement and checked against the wire bytes.
test('uint64 is exact on both sides of the signed limit', function (int $signed, string $wire, string $decimal): void {
    $value = new Value();
    $value->setUintValue($signed);

    expect(bin2hex($value->serializeToString()))->toBe($wire)
        ->and(received($value))->toEqual(new PropertyValue(ValueType::Uint64, $decimal));
})->with([
    '2^53+1' => [9007199254740993, '208180808080808010', '9007199254740993'],
    '2^63' => [PHP_INT_MIN, '2080808080808080808001', '9223372036854775808'],
    '2^64-1' => [-1, '20ffffffffffffffffff01', '18446744073709551615'],
]);

test('an unsigned decimal accepts the strings a runtime may return', function (): void {
    expect(UnsignedDecimal::fromWire('18446744073709551615'))->toBe('18446744073709551615')
        ->and(UnsignedDecimal::fromWire('-1'))->toBe('18446744073709551615')
        ->and(UnsignedDecimal::fromWire(0))->toBe('0')
        ->and(fn() => UnsignedDecimal::fromWire('18446744073709551616'))->toThrow(\RangeException::class);
});

test('each kind of value keeps its type', function (): void {
    $set = static function (string $setter, mixed $given): Value {
        $value = new Value();
        $value->$setter($given);

        return $value;
    };

    expect(received($set('setStringValue', '')))->toEqual(new PropertyValue(ValueType::String, ''))
        ->and(received($set('setBoolValue', false)))->toEqual(new PropertyValue(ValueType::Bool, false))
        ->and(received($set('setIntValue', PHP_INT_MIN)))->toEqual(new PropertyValue(ValueType::Int, '-9223372036854775808'))
        ->and(received($set('setDoubleValue', 0.25)))->toEqual(new PropertyValue(ValueType::Double, 0.25))
        ->and(received($set('setDoubleValue', NAN)))->toEqual(new PropertyValue(ValueType::Double, 'NaN'))
        ->and(received($set('setDoubleValue', -INF)))->toEqual(new PropertyValue(ValueType::Double, '-Infinity'))
        ->and(received($set('setDecimalValue', '1.10')))->toEqual(new PropertyValue(ValueType::Decimal, '1.10'))
        ->and(received($set('setBytesValue', "\x00\xff")))->toEqual(new PropertyValue(ValueType::Bytes, 'AP8='))
        ->and(received($set('setEnumValue', 'UP')))->toEqual(new PropertyValue(ValueType::Enum, 'UP'))
        ->and(received($set('setTimeValue', 1_798_761_600_000_000_001)))->toEqual(new PropertyValue(ValueType::Time, '2027-01-01T00:00:00.000000001Z'))
        ->and(received($set('setListValue', new ValueList(['values' => [$set('setUintValue', -1)]]))))
            ->toEqual(new PropertyValue(ValueType::List, [new PropertyValue(ValueType::Uint64, '18446744073709551615')]));
});

test('a value of no kind is refused', function (): void {
    expect(fn() => ValueMapper::map(new Value()))->toThrow(\Kadupul\ResourceGraph\Application\Error\GraphInternal::class);
});

test('times round trip and reject what is not RFC 3339', function (): void {
    expect(GraphTime::parse('2027-01-01T00:00:00.5Z'))->toBe(1_798_761_600_500_000_000)
        ->and(GraphTime::format(1_798_761_600_500_000_000))->toBe('2027-01-01T00:00:00.5Z')
        ->and(GraphTime::format(-1))->toBe('1969-12-31T23:59:59.999999999Z')
        ->and(GraphTime::format(0))->toBeNull();
    foreach (['2027-02-30T00:00:00Z', '2027-01-01', '2027-01-01T24:00:00Z', '1969-12-31T23:59:59Z', '2262-04-11T23:47:16.854775808Z', "2027-01-01T00:00:00Z\n"] as $text) {
        expect(GraphTime::parse($text))->toBeNull($text);
    }
});
