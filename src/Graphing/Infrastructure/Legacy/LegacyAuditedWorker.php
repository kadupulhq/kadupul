<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Query\AccessRefusal;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;

/**
 * One editor's worker: each call carries its own nonce, and each change is audited for
 * every record it names, as succeeded only once its answer is verified.
 */
final readonly class LegacyAuditedWorker
{
    /** @param array<string, callable(array<mixed>): \Throwable> $refusals as for LegacyTemplateWorker::run() */
    public function __construct(
        private LegacyTemplateWorker $worker,
        private AuditTrail $audit,
        private string $script,
        private string $marker,
        private string $targetType,
        private array $refusals,
    ) {}

    /**
     * A question to the worker that changes nothing.
     *
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    public function read(int $actorId, string $action, int $id, array $payload, float $timeout): array
    {
        return $this->worker->run($this->script, $this->marker, $actorId, $action, $id, $payload, bin2hex(random_bytes(16)), $timeout, $this->refusals);
    }

    /**
     * A list page, which answers with its records and whether more follow.
     *
     * @param array<string, mixed> $filters
     * @return array<mixed>
     * @throws \RuntimeException when the answer is not a list page
     */
    public function page(int $actorId, array $filters, float $timeout, string $unavailable): array
    {
        $result = $this->read($actorId, 'list', 0, $filters, $timeout);
        if (!is_array($result['records'] ?? null) || !is_bool($result['has_next'] ?? null)) {
            throw new \RuntimeException($unavailable);
        }

        return $result;
    }

    /**
     * A change to the named records, recorded as $event whatever it comes to. A verified
     * answer can name other records as written, such as the one a create made, or none.
     *
     * @template T
     * @param list<string> $targets
     * @param array<string, mixed> $payload
     * @param \Closure(array<mixed>): T $verify reads the answer, and throws when it does not prove the change
     * @param ?\Closure(T): list<string> $written the records to record for a success; none records nothing
     * @return T
     */
    public function change(string $event, array $targets, int $actorId, string $action, int $id, array $payload, float $timeout, \Closure $verify, ?\Closure $written = null): mixed
    {
        $nonce = bin2hex(random_bytes(16));
        $decision = AuditEvent::ALLOWED;
        $outcome = AuditEvent::FAILED;
        try {
            $result = $verify($this->worker->run($this->script, $this->marker, $actorId, $action, $id, $payload, $nonce, $timeout, $this->refusals));
            $outcome = AuditEvent::SUCCEEDED;
            if ($written !== null) {
                $targets = $written($result);
            }

            return $result;
        } catch (AccessRefusal $error) {
            $decision = AuditEvent::DENIED;
            $outcome = AuditEvent::DENIED;
            throw $error;
        } finally {
            foreach ($targets as $target) {
                LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $event, $this->targetType, $target, $decision, $outcome);
            }
        }
    }
}
