<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Domain;

use Kadupul\Alerting\Domain\Incident\IncidentStatus;

/** One bounded page, ordered by incident id, with an exclusive UTC cutoff. */
final readonly class HistoryRetention
{
    public const int MAX_INCIDENTS = 500;
    public const int MAX_NOTIFICATIONS = 1000;

    public function __construct(public int $before, public int $afterId = 0, public int $limit = 100)
    {
        if ($before < 1 || $before > 4_294_967_295 || $afterId < 0 || $afterId > 4_294_967_295 || $limit < 1 || $limit > self::MAX_INCIDENTS) {
            throw new \InvalidArgumentException('Invalid alert history cutoff, cursor or page size.');
        }
    }

    public function canRemoveIncident(string $status, ?int $activeRuleId, int $openedAt, ?int $endedAt, ?int $acknowledgedAt): bool
    {
        return in_array($status, [IncidentStatus::Closed->value, IncidentStatus::Orphaned->value], true)
            && $activeRuleId === null && $endedAt !== null && $endedAt >= $openedAt && $endedAt < $this->before
            && ($acknowledgedAt === null || $acknowledgedAt < $this->before);
    }

    public function canRemoveNotification(string $status, int $queuedAt, int $nextAttemptAt, ?int $sentAt): bool
    {
        return in_array($status, ['sent', 'suppressed', 'failed'], true)
            && $queuedAt < $this->before && $nextAttemptAt < $this->before
            && ($sentAt === null || $sentAt < $this->before)
            && ($status !== 'sent' || $sentAt !== null);
    }
}
