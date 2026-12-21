<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/**
 * Validated input for creating a device, with defaults filled in.
 */
final readonly class NewDevice
{
    public const DEFAULTS = ['description' => '', 'hostname' => '', 'notes' => '', 'location' => '', 'external_id' => '', 'enabled' => true,
        'host_template_id' => '0', 'site_id' => '0', 'poller_id' => '1', 'device_threads' => '1',
        'snmp_version' => '2', 'snmp_community' => '', 'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '[None]',
        'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '[None]', 'snmp_context' => '', 'snmp_engine_id' => '',
        'snmp_port' => '161', 'snmp_timeout' => '500', 'max_oids' => '10', 'bulk_walk_size' => '0',
        'availability_method' => '2', 'ping_method' => '1', 'ping_port' => '23', 'ping_timeout' => '500', 'ping_retries' => '2', 'use_default_credentials' => true];
    public const AUTH_PROTOCOLS = ['[None]', 'MD5', 'SHA', 'SHA224', 'SHA256', 'SHA384', 'SHA512'];
    public const PRIVACY_PROTOCOLS = ['[None]', 'DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'];

    /** @var array<string, bool|string> */
    public array $fields;

    /**
     * Validates the submitted fields and fills in DEFAULTS for the rest.
     * When "use_default_credentials" is true, device-specific SNMP secrets must be empty.
     *
     * @param array<string, mixed> $values
     * @throws \InvalidArgumentException When a field is unknown, malformed or out of range.
     */
    public function __construct(#[\SensitiveParameter] array $values)
    {
        if (array_diff_key($values, self::DEFAULTS) !== []) {
            throw new \InvalidArgumentException('Unexpected fields were submitted.');
        }
        $raw = array_replace(self::DEFAULTS, $values);
        $integers = ['host_template_id' => [0, 16777215], 'site_id' => [0, 4294967295], 'poller_id' => [1, 65535], 'device_threads' => [1, 255], 'snmp_port' => [0, 65535], 'snmp_timeout' => [1, 16777215], 'max_oids' => [0, 60], 'ping_port' => [0, 65535], 'ping_timeout' => [0, 4294967295], 'ping_retries' => [0, 100]];
        $enabled = true;
        $useDefaultCredentials = true;
        /** @var array<string, string> $text */
        $text = [];
        foreach ($raw as $key => $value) {
            if ($key === 'enabled') {
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException('Choose valid polling and credential options.');
                }
                $enabled = $value;
                continue;
            }
            if ($key === 'use_default_credentials') {
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException('Choose valid polling and credential options.');
                }
                $useDefaultCredentials = $value;
                continue;
            }
            if (isset($integers[$key]) && is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new \InvalidArgumentException('Device fields must contain valid text.');
            }
            $text[$key] = $value;
        }
        $device = new Device(0, '', '', '', true, '', '');
        $device->revise($text['description'], $text['hostname'], $text['notes'], $enabled, $text['location'], $text['external_id'], $device->revision());
        $text['description'] = $device->description();
        $text['hostname'] = $device->hostname();
        foreach ($integers as $key => [$minimum, $maximum]) {
            if (!ctype_digit($text[$key]) || strlen($text[$key]) > 10 || (int) $text[$key] < $minimum || (int) $text[$key] > $maximum) {
                throw new \InvalidArgumentException('A device numeric setting is outside its supported range.');
            }
        }
        foreach (['snmp_version' => ['0', '1', '2', '3'], 'availability_method' => ['0', '1', '2', '3', '4', '5', '6'], 'ping_method' => ['0', '1', '2', '3', '5'], 'snmp_auth_protocol' => self::AUTH_PROTOCOLS, 'snmp_priv_protocol' => self::PRIVACY_PROTOCOLS] as $key => $allowed) {
            if (!in_array($text[$key], $allowed, true)) {
                throw new \InvalidArgumentException('Select supported SNMP and availability settings.');
            }
        }
        if ($text['bulk_walk_size'] !== '-1' && (!ctype_digit($text['bulk_walk_size']) || strlen($text['bulk_walk_size']) > 3 || (int) $text['bulk_walk_size'] > 60)) {
            throw new \InvalidArgumentException('Bulk walk size must be -1, 0 or between 1 and 60.');
        }
        foreach (['snmp_community' => 100, 'snmp_username' => 50, 'snmp_password' => 50, 'snmp_priv_passphrase' => 200, 'snmp_context' => 64, 'snmp_engine_id' => 64] as $key => $limit) {
            if (mb_strlen($text[$key], 'UTF-8') > $limit) {
                throw new \InvalidArgumentException('An SNMP field exceeds its maximum length.');
            }
        }
        if ($useDefaultCredentials === true && ($text['snmp_community'] !== '' || $text['snmp_password'] !== '' || $text['snmp_priv_passphrase'] !== '')) {
            throw new \InvalidArgumentException('Clear Use configured credentials to enter device-specific credentials.');
        }
        if ($text['snmp_version'] === '3') {
            if (($useDefaultCredentials === false && $text['snmp_username'] === '') || ($text['snmp_priv_protocol'] !== '[None]' && $text['snmp_auth_protocol'] === '[None]')) {
                throw new \InvalidArgumentException('SNMPv3 requires a username; privacy also requires authentication.');
            }
            if ($useDefaultCredentials === false && (($text['snmp_auth_protocol'] !== '[None]' && strlen($text['snmp_password']) < 8) || ($text['snmp_priv_protocol'] !== '[None]' && strlen($text['snmp_priv_passphrase']) < 8))) {
                throw new \InvalidArgumentException('SNMPv3 authentication and privacy passphrases require at least 8 bytes.');
            }
        }
        $ordered = [];
        foreach (self::DEFAULTS as $key => $default) {
            $ordered[$key] = match ($key) {
                'enabled' => $enabled,
                'use_default_credentials' => $useDefaultCredentials,
                default => $text[$key],
            };
        }
        $this->fields = array_replace($ordered, (new DevicePolling(array_intersect_key($text, DevicePolling::DEFAULTS)))->fields);
    }
}
