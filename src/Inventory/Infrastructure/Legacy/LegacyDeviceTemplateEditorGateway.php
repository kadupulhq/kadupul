<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Runs bin/legacy-device-template-editor.php. Its answer counts only when it
 * echoes this request's actor, action, id and nonce and the process exited 0;
 * anything else is an unknown outcome. Every change attempt is audited,
 * including refusals.
 */
final readonly class LegacyDeviceTemplateEditorGateway implements DeviceTemplateEditorGateway
{
    public const string MARKER = 'KADUPUL_DEVICE_TEMPLATE_RESULT';
    /** The worker makes a handful of single-row statements. Only a sync reaches collectors, and it has its own timeout. */
    private const float TIMEOUT = 60.0;
    /** A sync pushes the template out to every device that uses it, which takes as long as the devices need. */
    private const float SYNC_TIMEOUT = 600.0;
    private const array LIST_KEYS = ['graph_templates', 'data_queries', 'available_graph_templates', 'available_data_queries'];

    public function __construct(private DatabaseConnection $database, private AuditTrail $audit, private string $projectDir, private float $timeout = self::TIMEOUT, private float $syncTimeout = self::SYNC_TIMEOUT) {}

    #[\Override]
    public function find(int $actorId, int $id): array
    {
        $result = $this->run($actorId, 'find', $id, []);
        $template = $result['template'] ?? null;
        $classes = $result['classes'] ?? null;
        if (!is_string($result['revision'] ?? null) || !is_array($classes) || ($id === 0) !== ($template === null)
            || ($template !== null && !self::row($template, $id))) {
            throw new \RuntimeException('Device template could not be verified.');
        }
        $choices = [];
        foreach ($classes as $key => $label) {
            if (!is_string($label) || $key === '') {
                throw new \RuntimeException('Device template could not be verified.');
            }
            $choices[(string) $key] = $label;
        }
        $lists = [];
        foreach (self::LIST_KEYS as $key) {
            $list = $result[$key] ?? null;
            if (!is_array($list) || !array_is_list($list)) {
                throw new \RuntimeException('Device template could not be verified.');
            }
            $items = [];
            foreach ($list as $item) {
                if (!is_array($item) || !is_int($item['id'] ?? null) || !is_string($item['name'] ?? null)) {
                    throw new \RuntimeException('Device template could not be verified.');
                }
                $items[] = ['id' => $item['id'], 'name' => $item['name']];
            }
            $lists[$key] = $items;
        }
        /** @var ?array{id: int, name: string, class: string} $template */
        return ['template' => $template, 'revision' => $result['revision'], 'classes' => $choices] + $lists;
    }

    #[\Override]
    public function save(int $actorId, int $id, DeviceTemplateSettings $settings, string $revision): array
    {
        $nonce = bin2hex(random_bytes(16));
        $target = $id > 0 ? (string) $id : 'new';
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $result = $this->run($actorId, 'save', $id, ['settings' => $settings->columns(), 'revision' => $revision], $nonce);
            $saved = $result['id'] ?? null;
            if (!is_int($saved) || $saved < 1 || ($id > 0 && $saved !== $id)) {
                throw new \RuntimeException('Save outcome is unknown. Reload before retrying.');
            }
            $target = (string) $saved;
            $outcome = AuditEvent::SUCCEEDED;

            return ['id' => $saved];
        } catch (InventoryAccessDenied $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'device-template.save', $target, $decision, $outcome);
        }
    }

    #[\Override]
    public function link(int $actorId, int $id, string $kind, int $itemId): void
    {
        $this->change($actorId, 'link', $id, $kind, $itemId);
    }

    #[\Override]
    public function unlink(int $actorId, int $id, string $kind, int $itemId): void
    {
        $this->change($actorId, 'unlink', $id, $kind, $itemId);
    }

    #[\Override]
    public function select(int $actorId, array $ids): array
    {
        $result = $this->run($actorId, 'select', 0, ['ids' => $ids]);
        $rows = $result['templates'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids)) {
            throw new \RuntimeException('Device templates could not be verified.');
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null) || !is_string($row['class'] ?? null)
                || !is_int($row['devices'] ?? null) || $row['devices'] < 0 || !is_string($row['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row['revision']) !== 1) {
                throw new \RuntimeException('Device templates could not be verified.');
            }
            $templates[] = ['id' => $row['id'], 'name' => $row['name'], 'class' => $row['class'], 'devices' => $row['devices'], 'revision' => $row['revision']];
        }

        return $templates;
    }

    #[\Override]
    public function delete(int $actorId, DeviceTemplateSelection $selection): void
    {
        $this->bulk($actorId, 'delete', $selection, [], static fn(array $result): null => null);
    }

    #[\Override]
    public function duplicate(int $actorId, DeviceTemplateSelection $selection, string $titleFormat): array
    {
        /** @var list<int> */
        return $this->bulk($actorId, 'duplicate', $selection, ['title_format' => $titleFormat], static function (array $result) use ($selection): array {
            $created = $result['ids'] ?? null;
            if (!is_array($created) || !array_is_list($created) || count($created) !== count($selection->revisions)) {
                throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
            }
            foreach ($created as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
                }
            }

            return $created;
        });
    }

    #[\Override]
    public function synchronize(int $actorId, DeviceTemplateSelection $selection): int
    {
        /** @var int */
        return $this->bulk($actorId, 'sync', $selection, [], static function (array $result): int {
            $warnings = $result['warnings'] ?? null;
            if (!is_int($warnings) || $warnings < 0) {
                throw new \RuntimeException('Sync outcome is unknown. Reload before retrying.');
            }

            return $warnings;
        }, $this->syncTimeout);
    }

    /**
     * One worker call for a whole selection, audited once per template under one correlation id.
     *
     * @param array<string, mixed> $payload
     * @param \Closure(array<mixed>): mixed $verify returns the checked result, or throws when the answer is not the expected one
     */
    private function bulk(int $actorId, string $action, DeviceTemplateSelection $selection, array $payload, \Closure $verify, ?float $timeout = null): mixed
    {
        $nonce = bin2hex(random_bytes(16));
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $verified = $verify($this->run($actorId, $action, 0, ['revisions' => $selection->revisions] + $payload, $nonce, $timeout));
            $outcome = AuditEvent::SUCCEEDED;

            return $verified;
        } catch (InventoryAccessDenied $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            foreach ($selection->ids() as $id) {
                $this->record($nonce, $actorId, 'device-template.' . $action, (string) $id, $decision, $outcome);
            }
        }
    }

    private function change(int $actorId, string $action, int $id, string $kind, int $itemId): void
    {
        $nonce = bin2hex(random_bytes(16));
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $this->run($actorId, $action, $id, ['kind' => $kind, 'item' => $itemId], $nonce);
            $outcome = AuditEvent::SUCCEEDED;
        } catch (InventoryAccessDenied $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'device-template.' . $action, (string) $id, $decision, $outcome);
        }
    }

    private function record(string $nonce, int $actorId, string $action, string $target, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($nonce, $actorId, $action, 'device-template', $target, $decision, $outcome));
        } catch (\Throwable) {
            // Audit failure does not change the confirmed persistence outcome.
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed> the verified result of an "ok" answer
     */
    private function run(int $actorId, string $action, int $id, array $payload, ?string $nonce = null, ?float $timeout = null): array
    {
        $nonce ??= bin2hex(random_bytes(16));
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        // A web request cannot use PHP_BINARY, which names the server there.
        $binary = is_string($configured) && trim($configured) !== '' ? $configured : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-device-template-editor.php'], $this->projectDir);
        $process->setInput(json_encode(['actor' => $actorId, 'action' => $action, 'id' => $id, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR));
        $process->setTimeout($timeout ?? $this->timeout);
        $process->run();
        if (preg_match('/^' . self::MARKER . '=(\{[^\r\n]+\})$/m', $process->getOutput(), $match) !== 1) {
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
        $result = $response['result'];
        $message = is_string($result['message'] ?? null) ? $result['message'] : '';
        switch ($response['status'] ?? null) {
            case 'denied':
                throw new InventoryAccessDenied(false);
            case 'conflict':
                throw new DeviceTemplateConflict('The device template changed since you opened this page. Reload before retrying.');
            case 'not_found':
                throw new DeviceTemplateNotFound($message !== '' ? $message : 'Device template not found.');
            case 'invalid':
                $parameters = [];
                foreach (is_array($result['parameters'] ?? null) ? $result['parameters'] : [] as $key => $value) {
                    if (is_string($key) && is_string($value)) {
                        $parameters[$key] = $value;
                    }
                }
                throw new DeviceTemplateRejected($message !== '' ? $message : 'Invalid command.', $parameters, is_string($result['field'] ?? null) ? $result['field'] : null);
            case 'ok':
                // An "ok" answer from a process that did not exit 0 is not a confirmed outcome.
                if ($process->isSuccessful()) {
                    return $result;
                }
        }
        throw new \RuntimeException('Operation failed. Reload before retrying.');
    }

    private static function row(mixed $row, int $id): bool
    {
        return is_array($row) && ($row['id'] ?? null) === $id && is_string($row['name'] ?? null) && is_string($row['class'] ?? null);
    }
}
