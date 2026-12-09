<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

/** Confirm PDO results for the GPRINT preset tables. */
final class GprintPresetSql extends LegacyPdoSql
{
    protected const string LABEL = 'GPRINT';
}
