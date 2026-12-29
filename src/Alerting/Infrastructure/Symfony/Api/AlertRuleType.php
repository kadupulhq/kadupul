<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

enum AlertRuleType: string
{
    /** The stored rule could not be read. It is not evaluated. */
    case Unspecified = 'TYPE_UNSPECIFIED';
    case Threshold = 'THRESHOLD';
    case Baseline = 'BASELINE';
}
