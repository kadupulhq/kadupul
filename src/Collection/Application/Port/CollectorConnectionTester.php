<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Port;

/** Opens and closes a connection to a remote collector's database, as the old Test Connection button did. */
interface CollectorConnectionTester
{
    /**
     * @param array{dbhost: string, dbuser: string, dbdefault: string, dbport: int, dbretries: int, dbssl: bool, dbsslkey: string, dbsslcert: string, dbsslca: string} $settings
     */
    public function connects(array $settings, #[\SensitiveParameter] string $password): bool;
}
