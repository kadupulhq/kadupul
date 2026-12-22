<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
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

    /**
     * The worker's message as it gave it, or the default when it gave none at all.
     *
     * @param array<mixed> $result
     */
    public static function stated(array $result, string $default): string
    {
        return is_string($result['message'] ?? null) ? $result['message'] : $default;
    }

    /**
     * The translation parameters of a refusal whose counts stay numbers.
     *
     * @param array<mixed> $result
     * @return array<string, string|int>
     */
    public static function scalarParameters(array $result): array
    {
        $parameters = [];
        foreach (is_array($result['parameters'] ?? null) ? $result['parameters'] : [] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $parameters[$key] = $value;
            }
        }

        return $parameters;
    }

    /**
     * What a Graph or Data Source save answered; an untemplated record is chosen in a first step.
     *
     * @param array<mixed> $result
     * @return array{id: int, changed: bool, untemplated_step: bool, host_id: int}
     * @throws \RuntimeException when the answer does not say what was saved
     */
    public static function saved(array $result): array
    {
        if (!is_int($result['id'] ?? null) || !is_bool($result['changed'] ?? null)) {
            throw new \RuntimeException('Save outcome could not be verified.');
        }

        return [
            'id' => $result['id'],
            'changed' => $result['changed'],
            'untemplated_step' => (bool) ($result['untemplated_step'] ?? false),
            'host_id' => is_int($result['host_id'] ?? null) ? $result['host_id'] : 0,
        ];
    }

    /**
     * The records a Graph or Data Source create wrote: none when it only chose what the
     * record is built from, else the new record, which only the answer names.
     *
     * @param array{id: int, changed: bool, untemplated_step: bool, host_id: int} $saved
     * @return list<string>
     */
    public static function created(array $saved): array
    {
        return $saved['untemplated_step'] ? [] : [(string) $saved['id']];
    }

    /** @param array<mixed> $result */
    public static function field(array $result): ?string
    {
        return is_string($result['field'] ?? null) ? $result['field'] : null;
    }

    /**
     * The templates a "select" answered: one per id asked for, in the same order.
     *
     * @param array<mixed> $result
     * @param list<int> $ids
     * @return list<array{id: int, name: string, graphs: int, revision: string}>
     * @throws \RuntimeException with $error when the answer does not match the ids
     */
    public static function selected(array $result, array $ids, string $error): array
    {
        $rows = $result['templates'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids)) {
            throw new \RuntimeException($error);
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null)
                || !is_int($row['graphs'] ?? null) || $row['graphs'] < 0 || !is_string($row['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row['revision']) !== 1) {
                throw new \RuntimeException($error);
            }
            $templates[] = ['id' => $row['id'], 'name' => $row['name'], 'graphs' => $row['graphs'], 'revision' => $row['revision']];
        }

        return $templates;
    }

    /**
     * Records one change attempt. Neither an event that can not be built nor a
     * failing trail changes the confirmed persistence outcome.
     */
    public static function audit(AuditTrail $audit, string $nonce, int $actorId, string $action, string $targetType, string $target, string $decision, string $outcome): void
    {
        try {
            $audit->record(new AuditEvent($nonce, $actorId, $action, $targetType, $target, $decision, $outcome));
        } catch (\Throwable) {
            // The worker's outcome stands.
        }
    }
}
