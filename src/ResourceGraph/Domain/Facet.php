<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

enum Facet: string
{
    case DesiredConfig = 'DESIRED_CONFIG';
    case ReportedConfig = 'REPORTED_CONFIG';
    case ObservedState = 'OBSERVED_STATE';
    case Derived = 'DERIVED';
}
