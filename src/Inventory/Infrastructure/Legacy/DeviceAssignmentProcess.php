<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use PDO;
use Symfony\Component\Process\Process;

/** Configured executable and fail-closed protocol shared by assignment adapters. */
final class DeviceAssignmentProcess
{
    /**
     * Runs the assignment worker for $kind in a separate PHP process and checks its reported outcome.
     * The command is passed as JSON on standard input. Anything other than an explicit "ok" result is treated as a failure, and a missing or malformed result as an unknown outcome.
     *
     * @param string $kind One of "collector", "template" or "associations".
     * @param array<string, mixed> $command The request for the worker.
     * @throws \InvalidArgumentException When $kind is unknown or the worker rejects the request as invalid.
     * @throws DeviceEditConflict When the worker reports that the device changed.
     * @throws InventoryAccessDenied When the worker reports that the actor may not make the change.
     * @throws \RuntimeException When the outcome is unknown or could not be confirmed.
     */
    public static function run(PDO $database, string $projectDir, string $kind, array $command): void
    {
        if (!in_array($kind, ['collector', 'template', 'associations'], true)) {
            throw new \InvalidArgumentException('Unknown assignment worker.');
        }
        $label = ucfirst($kind);
        $setting = $database->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $projectDir . '/bin/legacy-device-' . $kind . '.php'], $projectDir);
        $process->setTimeout(DeviceWorkerTimeout::assignment($kind, $command));
        $process->setInput(json_encode($command, JSON_THROW_ON_ERROR));
        $process->run();
        $marker = 'KADUPUL_' . strtoupper($kind) . '_RESULT';
        if (preg_match('/' . $marker . '=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException($label . ' assignment outcome is unknown.');
        }
        try {
            $decoded = json_decode($match[1], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException($label . ' assignment outcome is unknown.');
        }
        $status = is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '';
        if ($status === 'conflict') {
            throw new DeviceEditConflict('This device changed. Reload it before saving.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if ($status === 'invalid') {
            throw new \InvalidArgumentException('Select a valid device ' . ($kind === 'associations' ? 'association' : $kind) . '.');
        }
        if (!$process->isSuccessful() || $status !== 'ok') {
            throw new \RuntimeException($label . ' assignment could not be confirmed.');
        }
    }
}
