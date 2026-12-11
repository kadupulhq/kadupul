<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSaved;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * Runs bin/legacy-graph-template-editor.php. Its answer counts only when it
 * echoes this request's actor, action, id and nonce and the process exited 0;
 * anything else is an unknown outcome. Every change attempt is audited,
 * including refusals.
 */
final readonly class LegacyGraphTemplateEditorGateway implements GraphTemplateEditorGateway
{
    public const string MARKER = 'KADUPUL_GRAPH_TEMPLATE_RESULT';
    /** The worker makes a handful of statements on at most 100 rows. */
    private const float TIMEOUT = 60.0;
    /** A save pushes the template out to every graph of it, a delete, duplicate and resize reach every graph row of up to 100 templates, and a sync rebuilds each graph, all in one transaction. */
    private const float LONG_TIMEOUT = 3600.0;

    private LegacyTemplateWorker $worker;

    public function __construct(DatabaseConnection $database, private AuditTrail $audit, string $projectDir, private float $timeout = self::TIMEOUT)
    {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function find(int $actorId, int $id): array
    {
        $result = $this->run($actorId, 'find', $id, [], bin2hex(random_bytes(16)));
        if (!self::formVerified($result, $id)) {
            throw new \RuntimeException('Graph template could not be verified.');
        }

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, GraphTemplateEdit $edit, ?string $revision): GraphTemplateSaved
    {
        $nonce = bin2hex(random_bytes(16));
        $target = $id > 0 ? (string) $id : 'new';
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, 'save', $id, ['settings' => $edit->toArray(), 'revision' => $revision], $nonce, self::LONG_TIMEOUT);
            $saved = $result['id'] ?? null;
            if (!is_int($saved) || $saved < 1 || ($id > 0 && $saved !== $id) || !is_int($result['graphs'] ?? null) || $result['graphs'] < 0) {
                throw new \RuntimeException('Save outcome is unknown. Reload before retrying.');
            }
            $target = (string) $saved;
            $outcome[1] = AuditEvent::SUCCEEDED;

            return new GraphTemplateSaved($saved, $result['graphs']);
        } catch (GraphTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'graph-template.save', $target, ...$outcome);
        }
    }

    #[\Override]
    public function select(int $actorId, array $ids): array
    {
        $result = $this->run($actorId, 'select', 0, ['ids' => $ids], bin2hex(random_bytes(16)));
        $rows = $result['templates'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids)) {
            throw new \RuntimeException('Graph templates could not be verified.');
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null)
                || !is_int($row['graphs'] ?? null) || $row['graphs'] < 0 || !is_string($row['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row['revision']) !== 1) {
                throw new \RuntimeException('Graph templates could not be verified.');
            }
            $templates[] = ['id' => $row['id'], 'name' => $row['name'], 'graphs' => $row['graphs'], 'revision' => $row['revision']];
        }

        return $templates;
    }

    #[\Override]
    public function delete(int $actorId, GraphTemplateSelection $selection): void
    {
        $this->change($actorId, 'delete', $selection, ['revisions' => $selection->revisions]);
    }

    #[\Override]
    public function duplicate(int $actorId, GraphTemplateSelection $selection, string $titleFormat): array
    {
        $result = $this->change($actorId, 'duplicate', $selection, ['revisions' => $selection->revisions, 'title_format' => $titleFormat]);
        $created = $result['ids'] ?? null;
        if (!is_array($created) || !array_is_list($created) || count($created) !== count($selection->ids())) {
            throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
        }
        foreach ($created as $id) {
            if (!is_int($id) || $id < 1) {
                throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
            }
        }

        return $created;
    }

    #[\Override]
    public function resize(int $actorId, GraphTemplateSelection $selection, GraphTemplateResize $resize): void
    {
        $this->change($actorId, 'resize', $selection, ['revisions' => $selection->revisions, 'resize' => $resize->toArray()]);
    }

    #[\Override]
    public function sync(int $actorId, GraphTemplateSelection $selection, bool $quick): array
    {
        $result = $this->change($actorId, 'sync', $selection, ['revisions' => $selection->revisions, 'quick' => $quick]);
        $ids = $selection->ids();
        $rows = $result['templates'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids)) {
            throw new \RuntimeException('Sync outcome is unknown. Reload before retrying.');
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null) || !is_int($row['repairs'] ?? null) || $row['repairs'] < 0) {
                throw new \RuntimeException('Sync outcome is unknown. Reload before retrying.');
            }
            $templates[] = ['id' => $row['id'], 'name' => $row['name'], 'repairs' => $row['repairs']];
        }

        return $templates;
    }

    #[\Override]
    public function moveItemUp(int $actorId, int $templateId, int $itemId, string $revision): void
    {
        $this->changeItem($actorId, 'item_move_up', $templateId, $itemId, $revision);
    }

    #[\Override]
    public function moveItemDown(int $actorId, int $templateId, int $itemId, string $revision): void
    {
        $this->changeItem($actorId, 'item_move_down', $templateId, $itemId, $revision);
    }

    #[\Override]
    public function removeItem(int $actorId, int $templateId, int $itemId, string $revision): void
    {
        $this->changeItem($actorId, 'item_remove', $templateId, $itemId, $revision);
    }

    /** Runs a move or removal of one item and audits it, whatever the outcome. */
    private function changeItem(int $actorId, string $action, int $templateId, int $itemId, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, $action, $templateId, ['item' => $itemId, 'revision' => $revision], $nonce, self::LONG_TIMEOUT);
            if (($result['item'] ?? null) !== $itemId) {
                throw new \RuntimeException('Item outcome is unknown. Reload before retrying.');
            }
            $outcome[1] = AuditEvent::SUCCEEDED;
        } catch (GraphTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'graph-template.' . str_replace('_', '-', $action), $templateId . ':' . $itemId, ...$outcome);
        }
    }

    /**
     * Runs a change of a selection and audits it for every template in it, whatever the outcome.
     *
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    private function change(int $actorId, string $action, GraphTemplateSelection $selection, array $payload): array
    {
        $nonce = bin2hex(random_bytes(16));
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, $action, 0, $payload, $nonce, self::LONG_TIMEOUT);
            $outcome[1] = AuditEvent::SUCCEEDED;

            return $result;
        } catch (GraphTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            foreach ($selection->ids() as $id) {
                $this->record($nonce, $actorId, 'graph-template.' . $action, (string) $id, ...$outcome);
            }
        }
    }

    /**
     * A form is open for the template asked for, and for no other.
     *
     * @param array<mixed> $result
     */
    private static function formVerified(array $result, int $id): bool
    {
        $template = $result['template'] ?? null;
        $revision = $result['revision'] ?? null;
        $templateMatches = $id === 0 ? $template === null : is_array($template) && ($template['id'] ?? null) === $id && is_string($template['name'] ?? null)
            && is_bool($template['multiple'] ?? null) && is_bool($template['test_source'] ?? null);
        $rowId = $result['graph_template_graph_id'] ?? null;
        $itemsRevision = $result['items_revision'] ?? null;
        // Each entry is what the page parses: a field has a name, an item and an input an id, and an input a name.
        foreach (['fields' => 'name', 'items' => 'id', 'inputs' => 'id'] as $list => $key) {
            if (!is_array($result[$list] ?? null) || !array_is_list($result[$list])) {
                return false;
            }
            foreach ($result[$list] as $entry) {
                if (!is_array($entry) || !isset($entry[$key]) || ($list === 'inputs' && !is_string($entry['name'] ?? null))) {
                    return false;
                }
            }
        }

        return $templateMatches && is_int($rowId) && $rowId >= 0 && ($id > 0 || $rowId === 0) && is_string($revision) && preg_match($id > 0 ? '/\A[a-f0-9]{64}\z/D' : '/\A\z/D', $revision) === 1
            && is_int($result['graphs'] ?? null) && $result['graphs'] >= 0 && $result['fields'] !== []
            && is_string($itemsRevision) && preg_match($id > 0 ? '/\A[a-f0-9]{64}\z/D' : '/\A\z/D', $itemsRevision) === 1;
    }

    private function record(string $nonce, int $actorId, string $action, string $target, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($nonce, $actorId, $action, 'graph-template', $target, $decision, $outcome));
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
        return $this->worker->run('legacy-graph-template-editor.php', self::MARKER, $actorId, $action, $id, $payload, $nonce, $timeout ?? $this->timeout, [
            'denied' => static fn(): \Throwable => new GraphTemplateAccessDenied(false),
            'conflict' => static fn(): \Throwable => new GraphTemplateConflict('The graph templates changed since you opened this page. Reload before retrying.'),
            'not_found' => static fn(array $result): \Throwable => new GraphTemplateNotFound(LegacyTemplateWorker::message($result, 'Graph template not found.')),
            'invalid' => static fn(array $result): \Throwable => new GraphTemplateRejected(LegacyTemplateWorker::message($result, 'Invalid command.'), LegacyTemplateWorker::parameters($result), LegacyTemplateWorker::field($result)),
        ]);
    }
}
