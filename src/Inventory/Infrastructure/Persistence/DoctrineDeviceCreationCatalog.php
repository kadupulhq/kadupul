<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Kadupul\Inventory\Application\Port\DeviceCreationCatalog;
use Kadupul\Inventory\Application\Query\DeviceCreationChoices;
use Kadupul\Inventory\Domain\NewDevice;

/**
 * Builds the device creation form choices from the stored settings and reference tables.
 * Only an allow-list of settings is read, so stored credentials never reach the form.
 */
final readonly class DoctrineDeviceCreationCatalog implements DeviceCreationCatalog
{
    /**
     * Binds the catalog to the main connection.
     */
    public function __construct(private Connection $database) {}

    /**
     * Returns the default field values and the available templates, sites and collectors.
     * A default template, site or collector that no longer exists falls back to none (or to the first collector).
     */
    public function choices(): DeviceCreationChoices
    {
        $defaults = array_replace(NewDevice::DEFAULTS, [
            'site_id' => '1',
            'snmp_auth_protocol' => 'MD5',
            'snmp_priv_protocol' => 'DES',
            'ping_method' => '2',
            'ping_timeout' => '400',
            'ping_retries' => '1',
        ]);
        $mapping = [
            'default_template' => 'host_template_id',
            'default_site' => 'site_id',
            'default_poller' => 'poller_id',
            'max_get_size' => 'max_oids',
        ];
        foreach (['snmp_version', 'snmp_context', 'snmp_engine_id', 'snmp_auth_protocol', 'snmp_priv_protocol', 'snmp_port', 'snmp_timeout', 'device_threads', 'availability_method', 'ping_method', 'ping_port', 'ping_timeout', 'ping_retries'] as $name) {
            $mapping[$name] = $name;
        }

        // The allow-list keeps stored usernames, community strings and
        // passphrases out of the HTTP response.
        $settings = $this->database->fetchAllKeyValue(
            'SELECT name, value FROM settings WHERE name IN (?)',
            [array_keys($mapping)],
            [ArrayParameterType::STRING],
        );
        foreach ($settings as $name => $value) {
            if (!is_string($name) || !isset($mapping[$name])) {
                continue;
            }
            $text = is_scalar($value) ? (string) $value : '';
            if ($text !== '' || in_array($name, ['default_template', 'default_site', 'default_poller'], true)) {
                $defaults[$mapping[$name]] = $text;
            }
        }

        /** @var array<int, string> $templates */
        $templates = $this->database->fetchAllKeyValue('SELECT id, name FROM host_template WHERE id > 0 ORDER BY name, id');
        /** @var array<int, string> $sites */
        $sites = $this->database->fetchAllKeyValue('SELECT id, name FROM sites WHERE id > 0 ORDER BY name, id');
        /** @var array<int, string> $pollers */
        $pollers = $this->database->fetchAllKeyValue("SELECT id, name FROM poller WHERE id > 0 AND disabled = '' ORDER BY name, id");
        foreach (['host_template_id' => $templates, 'site_id' => $sites, 'poller_id' => $pollers] as $field => $choices) {
            $id = (int) $defaults[$field];
            $defaults[$field] = isset($choices[$id]) ? $id : ($field === 'poller_id' ? (array_key_first($pollers) ?? 1) : 0);
        }

        return new DeviceCreationChoices($defaults, $templates, $sites, $pollers);
    }
}
