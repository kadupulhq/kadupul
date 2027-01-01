<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/**
 * One typed value, already exact: uint64, int64 and decimal are strings, time
 * is RFC 3339, bytes are base64, and only a double is a float. A non-finite
 * double is "NaN", "Infinity" or "-Infinity", as the protobuf JSON mapping has it.
 */
final readonly class PropertyValue
{
    /** @param string|bool|float|list<PropertyValue>|null $value a time that is not set is null */
    public function __construct(public ValueType $type, public string|bool|float|array|null $value) {}
}
