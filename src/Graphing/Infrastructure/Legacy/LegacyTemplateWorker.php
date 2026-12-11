<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Runs one of the bin/legacy-*-template-editor.php workers for a gateway. An answer counts only
 * when it is framed by the worker's marker, echoes this request's actor, action, id and nonce
 * and the process exited 0; anything else is an unknown outcome. The gateway maps the worker's
 * refusals to its own exceptions.
 */
final readonly class LegacyTemplateWorker
{
    public function __construct(private DatabaseConnection $database, private string $projectDir) {}

    /**
     * @param array<string, mixed> $payload
     * @param array<string, callable(array<mixed>): \Throwable> $refusals the exception for each status the worker answers other than "ok"
     * @return array<mixed> the verified result of an "ok" answer
     */
    public function run(string $script, string $marker, int $actorId, string $action, int $id, array $payload, string $nonce, float $timeout, array $refusals): array
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        // A web request cannot use PHP_BINARY, which names the server there.
        $binary = is_string($configured) && trim($configured) !== '' ? $configured : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/' . $script], $this->projectDir);
        $process->setInput(json_encode(['actor' => $actorId, 'action' => $action, 'id' => $id, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR));
        $process->setTimeout($timeout);
        $process->run();
        if (preg_match('/^' . $marker . '=(\{[^\r\n]+\})$/m', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Operation outcome is unknown. Reload before retrying.');
        }
        $response = json_decode($match[1], true, 16);
        if (!is_array($response)) {
            throw new \RuntimeException('Operation outcome is unknown. Reload before retrying.');
        }
        if (($response['actor'] ?? null) !== $actorId || ($response['action'] ?? null) !== $action
            || ($response['request_id'] ?? null) !== $id || ($response['nonce'] ?? null) !== $nonce || !is_array($response['result'] ?? null)) {
            throw new \RuntimeException('Operation outcome could not be verified.');
        }
        $status = $response['status'] ?? null;
        if (is_string($status) && isset($refusals[$status])) {
            throw $refusals[$status]($response['result']);
        }
        // An "ok" answer from a process that did not exit 0 is not a confirmed outcome.
        if ($status === 'ok' && $process->isSuccessful()) {
            return $response['result'];
        }
        throw new \RuntimeException('Operation failed. Reload before retrying.');
    }

    /**
     * The worker's message, or the default when it gave none.
     *
     * @param array<mixed> $result
     */
    public static function message(array $result, string $default): string
    {
        return is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : $default;
    }

    /**
     * The translation parameters of a worker's refusal.
     *
     * @param array<mixed> $result
     * @return array<string, string>
     */
    public static function parameters(array $result): array
    {
        $parameters = [];
        foreach (is_array($result['parameters'] ?? null) ? $result['parameters'] : [] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $parameters[$key] = $value;
            }
        }

        return $parameters;
    }

    /** @param array<mixed> $result */
    public static function field(array $result): ?string
    {
        return is_string($result['field'] ?? null) ? $result['field'] : null;
    }
}
