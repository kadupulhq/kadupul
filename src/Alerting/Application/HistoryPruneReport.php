<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application;

final readonly class HistoryPruneReport
{
    public function __construct(public int $examined, public int $incidents, public int $notifications, public int $afterId) {}
}
