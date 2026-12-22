<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\GraphTemplateItemEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(GraphTemplateItemEditorGateway::class)]
final readonly class LegacyGraphTemplateItemEditorGateway implements GraphTemplateItemEditorGateway
{
    private const float TIMEOUT = 60.0;
    private const float LONG_TIMEOUT = 3600.0;

    private LegacyTemplateWorker $worker;

    public function __construct(
        DatabaseConnection $database,
        private AuditTrail $audit,
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
        private float $timeout = self::TIMEOUT,
    ) {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function findItem(int $actorId, int $templateId, int $itemId, ?int $dataTemplateId = null): array
    {
        $payload = ['item' => $itemId];
        if ($dataTemplateId !== null) {
            $payload['data_template_id'] = $dataTemplateId;
        }
        $result = $this->run($actorId, 'item_find', $templateId, $payload, bin2hex(random_bytes(16)));
        $template = $result['template'] ?? null;
        $item = $result['item'] ?? null;
        $revision = $result['items_revision'] ?? null;
        if (!is_array($template) || ($template['id'] ?? null) !== $templateId || !is_string($template['name'] ?? null)
            || ($itemId === 0 ? $item !== null : (!is_array($item) || ($item['id'] ?? null) !== $itemId))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            throw new \RuntimeException('Graph template item could not be verified.');
        }

        return $result;
    }

    #[\Override]
    public function saveItem(int $actorId, int $templateId, int $itemId, GraphTemplateItemEdit $edit, string $revision): int
    {
        $nonce = bin2hex(random_bytes(16));
        $target = $templateId . ':' . ($itemId > 0 ? (string) $itemId : 'new');
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, 'item_save', $templateId, [
                'item' => $itemId,
                'revision' => $revision,
                'settings' => $edit->toArray(),
            ], $nonce, self::LONG_TIMEOUT);
            $saved = $result['item'] ?? null;
            if (!is_int($saved) || $saved < 1 || ($itemId > 0 && $saved !== $itemId)) {
                throw new \RuntimeException('Item save outcome is unknown. Reload before retrying.');
            }
            $target = $templateId . ':' . $saved;
            $outcome[1] = AuditEvent::SUCCEEDED;

            return $saved;
        } catch (GraphTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, 'graph-template.item-save', 'graph-template', $target, ...$outcome);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    private function run(int $actorId, string $action, int $id, array $payload, string $nonce, ?float $timeout = null): array
    {
        return $this->worker->run('legacy-graph-template-editor.php', LegacyGraphTemplateEditorGateway::MARKER, $actorId, $action, $id, $payload, $nonce, $timeout ?? $this->timeout, [
            'denied' => static fn(): \Throwable => new GraphTemplateAccessDenied(false),
            'conflict' => static fn(): \Throwable => new GraphTemplateConflict('The items of the Graph Template changed since you opened this page. Reload before retrying.'),
            'not_found' => static fn(array $result): \Throwable => new GraphTemplateNotFound(LegacyTemplateWorker::message($result, 'Graph Template item not found.')),
            'invalid' => static fn(array $result): \Throwable => new GraphTemplateRejected(LegacyTemplateWorker::message($result, 'Invalid command.'), LegacyTemplateWorker::parameters($result), LegacyTemplateWorker::field($result)),
        ]);
    }
}
