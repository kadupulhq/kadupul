<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application;

use Kadupul\Alerting\Application\Port\AlertingLog;
use Kadupul\Alerting\Application\Port\IncidentHistory;
use Kadupul\Alerting\Domain\HistoryRetention;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;

/** Trusted CLI maintenance; no web route or poller invokes this use case. */
final readonly class PruneHistory
{
    public function __construct(private IncidentHistory $history, private AuditTrail $audit, private AlertingLog $logger) {}

    public function __invoke(HistoryRetention $retention, bool $execute = false): HistoryPruneReport
    {
        $outcome = AuditEvent::FAILED;
        try {
            $report = $this->history->prune($retention, $execute);
            $outcome = AuditEvent::SUCCEEDED;

            return $report;
        } finally {
            if ($execute) {
                try {
                    $this->audit->record(new AuditEvent(
                        bin2hex(random_bytes(16)),
                        null,
                        'alerting.history.prune',
                        'alert_incident',
                        $retention->before . ':' . $retention->afterId . ':' . $retention->limit,
                        AuditEvent::ALLOWED,
                        $outcome,
                    ));
                } catch (\Throwable) {
                    $this->logger->warning('Alert history cleanup audit could not be recorded.');
                }
            }
        }
    }
}
