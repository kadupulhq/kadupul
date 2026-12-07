<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveredDeviceAdder;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Process\Process;

/**
 * automation_find_os() and automation_add_device() need the legacy
 * bootstrap, and adding a device runs api_device_save() with its plugin
 * hooks, so bin/legacy-discovered-device-add.php does both.
 */
#[AsAlias(DiscoveredDeviceAdder::class)]
final readonly class LegacyDiscoveredDeviceAdder implements DiscoveredDeviceAdder
{
    public const string MARKER = 'KADUPUL_DISCOVERED_DEVICE_ADD_RESULT';
    private const array OUTCOMES = [self::ADDED, self::FAILED, self::MISSING];
    // Template application can walk a device's data queries, so each device gets its own allowance.
    private const int BASE_SECONDS = 60;
    private const int DEVICE_SECONDS = 30;

    public function __construct(
        private DatabaseConnection $database,
        private AuditTrail $audit,
        private AutomationTemplateAccess $access,
        private string $projectDir,
    ) {}

    public function suggest(array $ids): array
    {
        $result = $this->run(['command' => 'suggest', 'devices' => $ids], self::BASE_SECONDS);
        $template = $result['host_template'] ?? null;
        $availability = $result['availability_method'] ?? null;
        if (!is_int($template) || !is_int($availability) || $template < 0 || $availability < 0) {
            throw new \RuntimeException('The Device Template suggestion was not confirmed.');
        }
        return ['host_template' => $template, 'availability_method' => $availability];
    }

    public function add(int $actorId, array $ids, int $pollerId, int $hostTemplate, int $availabilityMethod): array
    {
        // Recorded as denied until the recheck passes, as the audited writes do.
        $decision = $outcome = AuditEvent::DENIED;
        try {
            // The realm may have been withdrawn since the request began; this is the last check before anything is added.
            // assertCurrent() needs the caller's write transaction, and the worker writes on its own connection.
            if ($this->access->authorize()->id !== $actorId) {
                throw new AutomationTemplateAccessDenied(false);
            }
            $decision = AuditEvent::ALLOWED;
            $outcome = AuditEvent::FAILED;
            $outcomes = self::outcomes($this->run([
                'command' => 'add',
                'actor' => $actorId,
                'devices' => $ids,
                'poller_id' => $pollerId,
                'host_template' => $hostTemplate,
                'availability_method' => $availabilityMethod,
            ], self::BASE_SECONDS + self::DEVICE_SECONDS * count($ids)), $ids);
            $outcome = AuditEvent::SUCCEEDED;
            return $outcomes;
        } finally {
            // As the audited bulk writes do, the target is the type: a list of IDs is not a valid audit target.
            try {
                $this->audit->record(new AuditEvent(bin2hex(random_bytes(16)), $actorId, 'automation.discovered_device.add', 'automation_device', 'automation_device', $decision, $outcome));
            } catch (\Throwable) {
                // Audit failure does not change the worker's confirmed outcome.
            }
        }
    }

    /**
     * The worker's report must name exactly the requested results.
     *
     * @param array<string, mixed> $result
     * @param non-empty-list<int> $ids
     * @return array<int, array{outcome: self::ADDED|self::FAILED|self::MISSING, description: string}>
     */
    public static function outcomes(array $result, array $ids): array
    {
        $reported = is_array($result['devices'] ?? null) ? $result['devices'] : [];
        if (count($reported) !== count($ids)) {
            throw new \RuntimeException('Adding the devices was not confirmed.');
        }
        $outcomes = [];
        foreach ($ids as $id) {
            $row = $reported[(string) $id] ?? null;
            if (!is_array($row) || !in_array($row['outcome'] ?? null, self::OUTCOMES, true) || !is_string($row['description'] ?? null)) {
                throw new \RuntimeException('Adding the devices was not confirmed.');
            }
            $outcomes[$id] = ['outcome' => $row['outcome'], 'description' => $row['description']];
        }
        return $outcomes;
    }

    /**
     * The worker's single marker line, decoded, when it reports success.
     *
     * @return array<string, mixed>
     */
    public static function result(string $output): array
    {
        if (preg_match_all('/^' . self::MARKER . '=(\{[^\r\n]+\})$/m', $output, $matches) !== 1) {
            throw new \RuntimeException('The worker reported no outcome.');
        }
        $decoded = json_decode($matches[1][0], true, 5);
        if (!is_array($decoded) || ($decoded['status'] ?? null) !== 'ok') {
            throw new \RuntimeException('The worker did not confirm its outcome.');
        }
        $result = [];
        foreach ($decoded as $field => $value) {
            $result[is_string($field) ? $field : throw new \RuntimeException('The worker did not confirm its outcome.')] = $value;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function run(array $command, int $timeout): array
    {
        $process = new Process([$this->binary(), $this->projectDir . '/bin/legacy-discovered-device-add.php'], $this->projectDir);
        $process->setTimeout($timeout);
        $process->setInput(json_encode($command, JSON_THROW_ON_ERROR));
        $process->run();
        $result = self::result($process->getOutput());
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('The worker did not confirm its outcome.');
        }
        return $result;
    }

    private function binary(): string
    {
        // A web SAPI's PHP_BINARY names the server, so use the configured CLI
        // interpreter as the other legacy workers do.
        $statement = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $statement === false ? false : $statement->fetchColumn();
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
    }
}
