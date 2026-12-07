<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application\Port;

use Kadupul\Alerting\Application\HistoryPruneReport;
use Kadupul\Alerting\Domain\HistoryRetention;

interface IncidentHistory
{
    /** Preview one page, or atomically delete its eligible incidents and notifications. */
    public function prune(HistoryRetention $retention, bool $execute): HistoryPruneReport;
}
