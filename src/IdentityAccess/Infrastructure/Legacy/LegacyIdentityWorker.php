<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\EditConflict;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Domain\EditTargetNotFound;
use Kadupul\IdentityAccess\Domain\SelectionPartlyChanged;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/** Runs the account, user and user group workers, and audits what they change. */
final readonly class LegacyIdentityWorker
{
    private const float TIMEOUT = 30.0;

    public function __construct(
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $runner,
        private AuditTrail $audit,
        private SharedSession $session,
        private RequestStack $requests,
    ) {}

    /**
     * @param array<string, mixed> $command
     * @param \Closure(string, array<string, mixed>): (EditTargetNotFound|EditConflict|EditRejected|null) $refusal
     *     the refusal a worker status and result stand for, or null when the status is not a refusal
     * @param string $failed the error for a worker that neither succeeded nor refused
     * @return array<string, mixed>
     */
    public function run(string $script, string $marker, array $command, \Closure $refusal, string $failed): array
    {
        $run = $this->runner->run($script, $marker, $command, self::TIMEOUT);

        /** @var array<string, mixed> $result */
        $result = $run['result'];
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        $error = $refusal($status, $result);
        if ($error === null && (!$run['ok'] || $status !== 'ok')) {
            $error = new \RuntimeException($failed);
        }
        if ($error === null) {
            return $result;
        }
        $changed = array_values(array_filter(is_array($result['changed'] ?? null) ? $result['changed'] : [], is_int(...)));
        $skipped = self::skipped($result);

        throw $changed === [] && $skipped === [] ? $error : new SelectionPartlyChanged($changed, $skipped, $error);
    }

    /** @param array<string, mixed> $result */
    public static function message(array $result, string $default): string
    {
        return is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : $default;
    }

    /** @param array<string, mixed> $result */
    public static function field(array $result): ?string
    {
        return is_string($result['field'] ?? null) && $result['field'] !== '' ? $result['field'] : null;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, int|string>
     */
    public static function parameters(array $result): array
    {
        $parameters = [];
        if (is_array($result['parameters'] ?? null)) {
            foreach ($result['parameters'] as $name => $value) {
                if (is_string($name) && (is_string($value) || is_int($value))) {
                    $parameters[$name] = $value;
                }
            }
        }

        return $parameters;
    }

    /**
     * The records of a selection that the worker left as they were, each with the reason.
     *
     * @param array<string, mixed> $result
     * @return list<array{id: int, name: string, message: string}>
     */
    public static function skipped(array $result): array
    {
        $skipped = [];
        foreach (is_array($result['skipped'] ?? null) ? $result['skipped'] : [] as $record) {
            if (is_array($record) && is_int($record['id'] ?? null) && is_string($record['name'] ?? null) && is_string($record['message'] ?? null)) {
                $skipped[] = ['id' => $record['id'], 'name' => $record['name'], 'message' => $record['message']];
            }
        }

        return $skipped;
    }

    /**
     * What a worker needs of the browser request to resume its session.
     *
     * @return array<string, string>
     */
    public function browserServer(): array
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null) {
            return [];
        }
        $server = [];
        foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT'] as $key) {
            $value = $request->server->get($key);
            if (is_string($value) && !str_contains($value, "\0")) {
                $server[$key] = $value;
            }
        }
        $server['HTTPS'] = $request->isSecure() ? 'on' : 'off';

        return $server;
    }

    /**
     * The actor's own browser session, for a write that changes it. Outside a
     * request there is none; within one, a missing or foreign session is refused.
     *
     * @return array{session_id: string, session_path: string}
     */
    public function actorSession(int $actorId, string $unavailable): array
    {
        $sessionActor = $this->session->read()['sess_user_id'] ?? null;
        $sessionId = session_id();
        if (($sessionActor === $actorId || $sessionActor === (string) $actorId) && is_string($sessionId) && $sessionId !== '') {
            return ['session_id' => $sessionId, 'session_path' => (string) session_save_path()];
        }
        if ($this->requests->getCurrentRequest() !== null) {
            throw new \RuntimeException($unavailable);
        }

        return ['session_id' => '', 'session_path' => ''];
    }

    /**
     * Runs one write and records its outcome for every record it is for. A
     * created record is audited under the id the worker saved, and one that the
     * worker skipped as denied. When a bulk action stops, the records it had
     * already changed are still audited as changed.
     *
     * @param string|list<string> $targetIds
     * @param \Closure(): array<string, mixed> $write
     * @return array<string, mixed>
     */
    public function audited(int $actorId, string $action, string $targetType, string|array $targetIds, \Closure $write): array
    {
        $correlationId = bin2hex(random_bytes(16));
        $record = function (string $targetId, string $decision, string $outcome) use ($correlationId, $actorId, $action, $targetType): void {
            $this->record($correlationId, $actorId, $action, $targetType, $targetId, $decision, $outcome);
        };
        $targetIds = (array) $targetIds;
        try {
            $result = $write();
        } catch (\Throwable $error) {
            [$changed, $skipped, $reason] = $error instanceof SelectionPartlyChanged
                ? [$error->changed, array_column($error->skipped, 'id'), $error->reason]
                : [[], [], $error];
            $refused = $reason instanceof EditTargetNotFound || $reason instanceof EditConflict || $reason instanceof EditRejected;
            foreach ($targetIds as $targetId) {
                match (true) {
                    in_array((int) $targetId, $changed, true) => $record($targetId, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED),
                    $refused || in_array((int) $targetId, $skipped, true) => $record($targetId, AuditEvent::DENIED, AuditEvent::DENIED),
                    default => $record($targetId, AuditEvent::ALLOWED, AuditEvent::FAILED),
                };
            }
            throw $error;
        }
        $savedId = $result['saved_id'] ?? null;
        $skipped = array_column(self::skipped($result), 'id');
        foreach (is_int($savedId) && $savedId > 0 ? [(string) $savedId] : $targetIds as $targetId) {
            in_array((int) $targetId, $skipped, true)
                ? $record($targetId, AuditEvent::DENIED, AuditEvent::DENIED)
                : $record($targetId, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
        }

        return $result;
    }

    /** Neither an unavailable audit trail nor an event it refuses changes the outcome of the write. */
    public function record(string $correlationId, int $actorId, string $action, string $targetType, string $targetId, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($correlationId, $actorId, $action, $targetType, $targetId, $decision, $outcome));
        } catch (\Throwable) {
        }
    }
}
