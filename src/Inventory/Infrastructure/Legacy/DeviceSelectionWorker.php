<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use PDO;
use Symfony\Component\Process\Process;

/** Runs a worker over a device selection; each adapter decides what its reported status means. */
final class DeviceSelectionWorker
{
    /**
     * @param array<string, mixed> $request Sent to the worker as JSON on standard input.
     * @param non-empty-string $marker The worker's result prefix.
     * @param int<1, max> $depth Nesting limit for the reported result.
     * @return array{string, bool} the reported status, "" when it names none, and whether the process succeeded
     * @throws \RuntimeException With $unknown when the worker reports no readable result.
     */
    public static function run(PDO $database, string $projectDir, string $script, array $request, string $marker, int $depth, string $unknown): array
    {
        $setting = $database->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $projectDir . '/bin/' . $script], $projectDir);
        $process->setTimeout(120);
        $process->setInput(json_encode($request, JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/' . $marker . '=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException($unknown);
        }
        try {
            $decoded = json_decode($match[1], true, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException($unknown, 0, $error);
        }

        return [is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '', $process->isSuccessful()];
    }
}
