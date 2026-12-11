<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

/**
 * automation_devices.php's Add Device, for bin/legacy-discovered-device-add.php:
 * the Device Template suggestion its confirmation showed, and the per-device
 * settings it passed to automation_add_device(). The worker supplies the legacy
 * calls, so this class runs only inside the legacy bootstrap.
 */
final readonly class LegacyDiscoveredDeviceAdd
{
    private const int MAX_DEVICES = 100;

    /**
     * @param \Closure(): mixed $read reads the worker's JSON command
     * @param \Closure(): mixed $strict makes a failed database read throw
     * @param \Closure(non-empty-list<int>): mixed $suggestRows the selected results' sysName and sysDescr, in ID order
     * @param \Closure(string, string): mixed $findOs automation_find_os() for a sysDescr and sysName
     * @param \Closure(int): void $session starts the actor's session, clearing earlier messages
     * @param \Closure(int): mixed $device the automation_devices row
     * @param \Closure(mixed): mixed $network the ping options of the network that found the device
     * @param \Closure(array<mixed>): mixed $add automation_add_device()
     * @param string $note the note legacy gave each added device
     */
    public function __construct(
        private \Closure $read,
        private \Closure $strict,
        private \Closure $suggestRows,
        private \Closure $findOs,
        private \Closure $session,
        private \Closure $device,
        private \Closure $network,
        private \Closure $add,
        private string $note,
    ) {}

    /** @return array<string, mixed> */
    public function run(): array
    {
        try {
            $command = ($this->read)();
            $ids = self::devices($command);
            // A failed read must not read as a missing result or an unmatched rule.
            ($this->strict)();
            return $command['command'] === 'suggest' ? $this->suggest($command, $ids) : $this->addDevices($command, $ids);
        } catch (\Throwable) {
            return ['status' => 'failed'];
        }
    }

    /**
     * @phpstan-assert array{command: 'suggest'|'add'} $command
     * @return non-empty-list<int>
     */
    private static function devices(mixed $command): array
    {
        $ids = is_array($command) ? ($command['devices'] ?? null) : null;
        if (!is_array($command) || !in_array($command['command'] ?? null, ['suggest', 'add'], true)
            || !is_array($ids) || $ids === [] || count($ids) > self::MAX_DEVICES || !array_is_list($ids)
            || array_filter($ids, static fn(mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new \InvalidArgumentException('Invalid command');
        }
        /** @var non-empty-list<int> $ids */
        return $ids;
    }

    /**
     * As the legacy confirmation did: one template only when every device matches the same one.
     *
     * @param array<mixed> $command
     * @param non-empty-list<int> $ids
     * @return array{status: 'ok', host_template: int, availability_method: int}
     */
    private function suggest(array $command, array $ids): array
    {
        if (array_diff(array_keys($command), ['command', 'devices']) !== []) {
            throw new \InvalidArgumentException('Invalid command');
        }
        $hostTemplate = 0;
        $availability = 0;
        $rows = ($this->suggestRows)($ids);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = is_array($row) ? $row : [];
            $os = ($this->findOs)(self::text($row['sysDescr'] ?? ''), self::text($row['sysName'] ?? ''));
            $template = is_array($os) && is_numeric($os['host_template'] ?? null) ? (int) $os['host_template'] : 0;
            if ($template <= 0 || ($hostTemplate !== 0 && $hostTemplate !== $template)) {
                return ['status' => 'ok', 'host_template' => 0, 'availability_method' => 0];
            }
            $hostTemplate = $template;
            $availability = is_numeric($os['availability_method'] ?? null) ? (int) $os['availability_method'] : 0;
        }
        return ['status' => 'ok', 'host_template' => $hostTemplate, 'availability_method' => $availability];
    }

    /**
     * @param array<mixed> $command
     * @param non-empty-list<int> $ids
     * @return array{status: 'ok', devices: array<int, array{outcome: string, description: string}>}
     */
    private function addDevices(array $command, array $ids): array
    {
        foreach (['actor', 'poller_id', 'host_template', 'availability_method'] as $field) {
            if (!is_int($command[$field] ?? null) || $command[$field] < 0) {
                throw new \InvalidArgumentException('Invalid command');
            }
        }
        if (array_diff(array_keys($command), ['command', 'actor', 'devices', 'poller_id', 'host_template', 'availability_method']) !== [] || $command['actor'] < 1) {
            throw new \InvalidArgumentException('Invalid command');
        }
        ($this->session)($command['actor']);
        $outcomes = [];
        foreach ($ids as $id) {
            $device = ($this->device)($id);
            if (!is_array($device) || $device === []) {
                $outcomes[$id] = ['outcome' => LegacyDiscoveredDeviceAdder::MISSING, 'description' => ''];
                continue;
            }
            $device['poller_id'] = $command['poller_id'];
            $device['host_template'] = $command['host_template'];
            $device['availability_method'] = $command['availability_method'];
            $device['notes'] = $this->note;
            $device['snmp_sysName'] = $device['sysName'] ?? '';
            // Ping options come from the network that found the device.
            $network = ($this->network)($device['network_id'] ?? 0);
            if (is_array($network) && $network !== []) {
                foreach (['ping_method', 'ping_port', 'ping_timeout', 'ping_retries'] as $option) {
                    $device[$option] = $network[$option] ?? null;
                }
            }
            $hostId = ($this->add)($device);
            $hostname = trim(self::text($device['hostname'] ?? ''));
            $outcomes[$id] = [
                'outcome' => (bool) $hostId ? LegacyDiscoveredDeviceAdder::ADDED : LegacyDiscoveredDeviceAdder::FAILED,
                'description' => $hostname !== '' ? self::text($device['hostname']) : self::text($device['ip'] ?? ''),
            ];
            // api_device_save() reports refusals through the session messages; one result's refusal must not mark the next.
            ($this->session)($command['actor']);
        }
        return ['status' => 'ok', 'devices' => $outcomes];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
