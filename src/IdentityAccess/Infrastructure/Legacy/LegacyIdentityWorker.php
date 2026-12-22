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
        $refused = $refusal($status, $result);
        if ($refused !== null) {
            throw $refused;
        }
        if (!$run['ok'] || $status !== 'ok') {
            throw new \RuntimeException($failed);
        }

        return $result;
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
     * Runs one write and records its outcome. A created record is audited under
     * the id the worker saved.
     *
     * @param \Closure(): array<string, mixed> $write
     * @return array<string, mixed>
     */
    public function audited(int $actorId, string $action, string $targetType, string $targetId, \Closure $write): array
    {
        $correlationId = bin2hex(random_bytes(16));
        try {
            $result = $write();
            $savedId = $result['saved_id'] ?? null;
            $actualTarget = is_int($savedId) && $savedId > 0 ? (string) $savedId : $targetId;
            $this->record($correlationId, $actorId, $action, $targetType, $actualTarget, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);

            return $result;
        } catch (EditTargetNotFound|EditConflict|EditRejected $error) {
            $this->record($correlationId, $actorId, $action, $targetType, $targetId, AuditEvent::DENIED, AuditEvent::DENIED);
            throw $error;
        } catch (\Throwable $error) {
            $this->record($correlationId, $actorId, $action, $targetType, $targetId, AuditEvent::ALLOWED, AuditEvent::FAILED);
            throw $error;
        }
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
