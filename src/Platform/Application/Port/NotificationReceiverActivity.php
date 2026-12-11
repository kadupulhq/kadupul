<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

/**
 * The managers.php Notifications tab, which chooses what each receiver is
 * sent, and its Logs tab with the purge.
 */
interface NotificationReceiverActivity
{
    /** Forwarding changes take at most this many notifications, every one shown on the confirmation page. */
    public const int MAX_SELECTION = 100;

    /** $snmpagent_event_severity in include/global_arrays.php. */
    public const array SEVERITIES = [1 => 'low', 2 => 'medium', 3 => 'high', 4 => 'critical'];

    /** @return list<string> the MIBs with cached objects, for the MIB filter */
    public function mibs(): array;

    /**
     * A page of SNMP notifications in the MIB cache, ordered by OID, and whether this receiver gets each one.
     *
     * @param array{filter: string, mib: string, rows: int, page: int} $filters mib '' for all
     * @return array{records: list<array{oid: string, name: string, mib: string, kind: string, max_access: string, description: string, monitored: bool}>, total: int}
     */
    public function notifications(int $receiverId, array $filters): array;

    /**
     * @param non-empty-list<string> $oids
     * @return array<string, array{name: string, mib: string}> the selected notifications that exist, by OID
     */
    public function findNotifications(array $oids): array;

    /**
     * Starts or stops sending the selected notifications to the receiver.
     *
     * @param non-empty-list<string> $oids
     * @throws \InvalidArgumentException when the receiver or a notification is gone
     * @throws \Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied
     */
    public function setForwarding(int $actorId, int $receiverId, array $oids, bool $forward): void;

    /**
     * A page of the receiver's notification log, newest first.
     *
     * @param array{filter: string, severity: int, rows: int, page: int} $filters severity 0 for all
     * @return array{records: list<array{id: int, time: int, severity: int, notification: string, description: string, varbinds: string}>, total: int}
     */
    public function log(int $receiverId, array $filters): array;

    /**
     * Deletes the receiver's notification log.
     *
     * @throws \InvalidArgumentException when the receiver is gone
     * @throws \Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied
     */
    public function purgeLog(int $actorId, int $receiverId): void;

    /** The num_rows_table setting, the page size "Default" means. */
    public function defaultRows(): int;
}
