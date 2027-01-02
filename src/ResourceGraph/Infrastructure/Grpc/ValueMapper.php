<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\Graph\Rpc\V1\Value;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Domain\GraphTime;
use Kadupul\ResourceGraph\Domain\PropertyValue;
use Kadupul\ResourceGraph\Domain\UnsignedDecimal;
use Kadupul\ResourceGraph\Domain\ValueType;

/** The one place a protobuf Value becomes an exact PHP value. */
final class ValueMapper
{
    private const int MAX_DEPTH = 8;

    public static function map(Value $value, int $depth = 0): PropertyValue
    {
        return match ($value->getKind()) {
            'string_value' => new PropertyValue(ValueType::String, $value->getStringValue()),
            'bool_value' => new PropertyValue(ValueType::Bool, $value->getBoolValue()),
            'int_value' => new PropertyValue(ValueType::Int, (string) $value->getIntValue()),
            'uint_value' => new PropertyValue(ValueType::Uint64, UnsignedDecimal::fromWire($value->getUintValue())),
            'double_value' => new PropertyValue(ValueType::Double, self::double($value->getDoubleValue())),
            'decimal_value' => new PropertyValue(ValueType::Decimal, $value->getDecimalValue()),
            'bytes_value' => new PropertyValue(ValueType::Bytes, base64_encode($value->getBytesValue())),
            'enum_value' => new PropertyValue(ValueType::Enum, $value->getEnumValue()),
            'time_value' => new PropertyValue(ValueType::Time, GraphTime::format((int) $value->getTimeValue())),
            'list_value' => new PropertyValue(ValueType::List, self::items($value, $depth + 1)),
            default => throw new GraphInternal('The graph daemon sent a value of no known kind.'),
        };
    }

    /** @return list<PropertyValue> */
    private static function items(Value $value, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new GraphInternal('The graph daemon sent a list nested too deeply.');
        }
        $items = [];
        foreach ($value->getListValue()?->getValues() ?? [] as $item) {
            $items[] = self::map($item, $depth);
        }

        return $items;
    }

    private static function double(float $value): float|string
    {
        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value > 0 ? 'Infinity' : '-Infinity',
            default => $value,
        };
    }

    private function __construct() {}
}
