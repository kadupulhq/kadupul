<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\Settings\SettingsSaveResult;

interface SettingsEditor
{
    /**
     * Validates and saves one tab, runs the global_settings_update hooks and
     * copies the rows to the remote data collectors.
     *
     * @param array<string, string|list<string>> $fields the submitted request values of the tab
     */
    public function save(int $actorId, string $tab, array $fields): SettingsSaveResult;

    /**
     * Sends the Mail tab's test message with the stored mail settings.
     *
     * @return list<string> the report email_test() printed, as plain lines
     */
    public function sendTestEmail(int $actorId): array;
}
