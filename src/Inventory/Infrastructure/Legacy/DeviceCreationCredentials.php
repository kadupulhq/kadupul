<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\NewDevice;

/** Resolve configured credentials only inside the authorized CLI worker. */
final class DeviceCreationCredentials
{
    /**
     * Fills a new device's SNMP credentials from the configured defaults when it asks to use them.
     * A device that supplies its own credentials is returned unchanged. A blank SNMP username also takes the configured one.
     *
     * @param callable(string): mixed $readSetting Returns the configured value for a setting name.
     */
    public function resolve(NewDevice $device, callable $readSetting): NewDevice
    {
        $fields = $device->fields;
        if ($fields['use_default_credentials'] === false) {
            return $device;
        }
        foreach (['snmp_community', 'snmp_password', 'snmp_priv_passphrase'] as $key) {
            $setting = $readSetting($key);
            $fields[$key] = is_scalar($setting) ? (string) $setting : '';
        }
        if (($fields['snmp_username'] ?? '') === '') {
            $username = $readSetting('snmp_username');
            $fields['snmp_username'] = is_scalar($username) ? (string) $username : '';
        }
        $fields['use_default_credentials'] = false;

        return new NewDevice($fields);
    }
}
