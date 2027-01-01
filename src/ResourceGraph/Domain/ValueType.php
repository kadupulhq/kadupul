<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum ValueType: string
{
    case String = 'string';
    case Bool = 'bool';
    case Int = 'int';
    case Uint64 = 'uint64';
    case Double = 'double';
    case Decimal = 'decimal';
    case Bytes = 'bytes';
    case Enum = 'enum';
    case Time = 'time';
    case List = 'list';
}
