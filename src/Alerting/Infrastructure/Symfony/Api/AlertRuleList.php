<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

/** One page of alert rules. */
final readonly class AlertRuleList
{
    /**
     * @param list<AlertRule> $alertRules
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(public array $alertRules, public ?string $nextPageToken) {}
}
