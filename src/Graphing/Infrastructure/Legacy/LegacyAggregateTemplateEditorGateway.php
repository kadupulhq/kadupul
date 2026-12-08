<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateSaved;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Runs bin/legacy-aggregate-template-editor.php. Its answer counts only when it
 * echoes this request's actor, action, id and nonce and the process exited 0;
 * anything else is an unknown outcome. Every change attempt is audited,
 * including refusals.
 */
final readonly class LegacyAggregateTemplateEditorGateway implements AggregateTemplateEditorGateway
{
    public const string MARKER = 'KADUPUL_AGGREGATE_TEMPLATE_RESULT';
    /** The worker makes a handful of statements on at most 100 rows. */
    private const float TIMEOUT = 60.0;
    /** A save regenerates every aggregate graph of the template in the same transaction. */

    public function __construct(private DatabaseConnection $database, private AuditTrail $audit, private string $projectDir, private float $timeout = self::TIMEOUT) {}

    #[\Override]
    public function find(int $actorId, int $id, int $graphTemplateId = 0): array
    {
        $result = $this->run($actorId, 'find', $id, $graphTemplateId > 0 ? ['graph_template_id' => $graphTemplateId] : [], bin2hex(random_bytes(16)));
        if (!self::formVerified($result, $id, $graphTemplateId)) {
            throw new \RuntimeException('Aggregate template could not be verified.');
        }

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, AggregateTemplateEdit $edit, ?string $revision): AggregateTemplateSaved
    {
        $nonce = bin2hex(random_bytes(16));
        $target = $id > 0 ? (string) $id : 'new';
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $result = $this->run($actorId, 'save', $id, ['settings' => $edit->toArray(), 'revision' => $revision], $nonce, 300.0);
            $saved = $result['id'] ?? null;
            if (!is_int($saved) || $saved < 1 || ($id > 0 && $saved !== $id) || !is_bool($result['changed'] ?? null) || !is_int($result['graphs'] ?? null) || $result['graphs'] < 0
                || (!$result['changed'] && $result['graphs'] !== 0)) {
                throw new \RuntimeException('Save outcome is unknown. Reload before retrying.');
            }
            $target = (string) $saved;
            $outcome = AuditEvent::SUCCEEDED;

            return new AggregateTemplateSaved($saved, $result['changed'], $result['graphs']);
        } catch (AggregateTemplateAccessDenied $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'aggregate-template.save', $target, $decision, $outcome);
        }
    }

    #[\Override]
    public function select(int $actorId, array $ids): array
    {
        $result = $this->run($actorId, 'select', 0, ['ids' => $ids], bin2hex(random_bytes(16)));
        $rows = $result['templates'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids)) {
            throw new \RuntimeException('Aggregate templates could not be verified.');
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null)
                || !is_int($row['graphs'] ?? null) || $row['graphs'] < 0 || !is_string($row['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row['revision']) !== 1) {
                throw new \RuntimeException('Aggregate templates could not be verified.');
            }
            $templates[] = ['id' => $row['id'], 'name' => $row['name'], 'graphs' => $row['graphs'], 'revision' => $row['revision']];
        }

        return $templates;
    }

    #[\Override]
    public function delete(int $actorId, AggregateTemplateSelection $selection): void
    {
        $nonce = bin2hex(random_bytes(16));
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $this->run($actorId, 'delete', 0, ['revisions' => $selection->revisions], $nonce);
            $outcome = AuditEvent::SUCCEEDED;
        } catch (AggregateTemplateAccessDenied $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            foreach ($selection->ids() as $id) {
                $this->record($nonce, $actorId, 'aggregate-template.delete', (string) $id, $decision, $outcome);
            }
        }
    }

    /**
     * A form is open for the graph template the template has or the first step chose, and for no other.
     *
     * @param array<mixed> $result
     */
    private static function formVerified(array $result, int $id, int $graphTemplateId): bool
    {
        $template = $result['template'] ?? null;
        $chosen = $result['graph_template'] ?? null;
        $revision = $result['revision'] ?? null;
        $chosenId = is_array($chosen) ? ($chosen['id'] ?? null) : null;
        $lists = [$result['graph_templates'] ?? null, ...($chosen === null ? [] : [$result['fields'] ?? null, $result['items'] ?? null, $result['color_templates'] ?? null])];
        $openForm = $chosen === null || (is_string($result['helpers'] ?? null) && is_array($result['choices'] ?? null) && is_array($result['defaults'] ?? null));
        $templateMatches = $template === null || (is_array($template) && ($template['id'] ?? null) === $id && ($template['graph_template_id'] ?? null) === $chosenId);

        return $templateMatches && ($id > 0) === ($template !== null) && ($id === 0 || $chosen !== null)
            && ($chosen === null || (is_int($chosenId) && ($graphTemplateId === 0 || $chosenId === $graphTemplateId)))
            && is_string($revision) && preg_match($id > 0 ? '/\A[a-f0-9]{64}\z/D' : '/\A\z/D', $revision) === 1
            && is_int($result['graphs'] ?? null) && $result['graphs'] >= 0
            && array_filter($lists, static fn(mixed $list): bool => !is_array($list) || !array_is_list($list)) === [] && $openForm;
    }

    private function record(string $nonce, int $actorId, string $action, string $target, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($nonce, $actorId, $action, 'aggregate-template', $target, $decision, $outcome));
        } catch (\Throwable) {
            // Audit failure does not change the confirmed persistence outcome.
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed> the verified result of an "ok" answer
     */
    private function run(int $actorId, string $action, int $id, array $payload, string $nonce, ?float $timeout = null): array
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        // A web request cannot use PHP_BINARY, which names the server there.
        $binary = is_string($configured) && trim($configured) !== '' ? $configured : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-aggregate-template-editor.php'], $this->projectDir);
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
                throw new AggregateTemplateAccessDenied(false);
            case 'conflict':
                throw new AggregateTemplateConflict('The aggregate templates changed since you opened this page. Reload before retrying.');
            case 'not_found':
                throw new AggregateTemplateNotFound($message !== '' ? $message : 'Aggregate template not found.');
            case 'invalid':
                $parameters = [];
                foreach (is_array($result['parameters'] ?? null) ? $result['parameters'] : [] as $key => $value) {
                    if (is_string($key) && is_string($value)) {
                        $parameters[$key] = $value;
                    }
                }
                throw new AggregateTemplateRejected($message !== '' ? $message : 'Invalid command.', $parameters, is_string($result['field'] ?? null) ? $result['field'] : null);
            case 'regeneration_failed':
                throw new AggregateTemplateRegenerationFailed('The aggregate graphs could not be regenerated, so nothing was saved.');
            case 'ok':
                // An "ok" answer from a process that did not exit 0 is not a confirmed outcome.
                if ($process->isSuccessful()) {
                    return $result;
                }
        }
        throw new \RuntimeException('Operation failed. Reload before retrying.');
    }
}
