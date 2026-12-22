<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Contract\DataQueryAnswer;
use Kadupul\Graphing\Contract\DataQueryWorker;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Process\Process;

#[AsAlias(DataQueryWorker::class)]
final readonly class LegacyDataQueryWorker implements DataQueryWorker
{
    private const float TIMEOUT = 30.0;

    public function __construct(private DatabaseConnection $database, private string $projectDir) {}

    #[\Override]
    public function ask(string $script, string $pattern, int $queryId): DataQueryAnswer
    {
        $process = new Process(
            [$this->php(), $this->projectDir . '/bin/' . $script],
            $this->projectDir,
            null,
            json_encode(['snmp_query_id' => $queryId], JSON_THROW_ON_ERROR),
            self::TIMEOUT,
        );
        $process->run();
        if (!$process->isSuccessful() || preg_match($pattern, $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException(self::UNREADABLE);
        }
        $answer = json_decode($match[1], true, 16);
        $result = is_array($answer) ? ($answer['result'] ?? null) : null;
        if (!is_array($answer) || ($answer['status'] ?? null) !== 'ok' || !is_array($result) || !is_array($result['fields'] ?? null)) {
            throw new \RuntimeException(self::UNREADABLE);
        }

        return new DataQueryAnswer($result, $result['fields']);
    }

    private function php(): string
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();

        // This runs in web requests, where PHP_BINARY names the server rather than the CLI interpreter.
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
    }
}
