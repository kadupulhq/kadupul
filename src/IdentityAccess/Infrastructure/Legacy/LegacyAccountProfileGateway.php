<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\AccountProfileGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Domain\AccountProfileState;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

#[AsAlias(AccountProfileGateway::class)]
final readonly class LegacyAccountProfileGateway implements AccountProfileGateway
{
    private const string SCRIPT = 'legacy-account-profile.php';
    private const string MARKER = 'KADUPUL_ACCOUNT_PROFILE_RESULT';
    private const string TARGET_TYPE = 'identity_access.account_profile';
    private const string PAGE_CSRF_ID = 'kadupul_page';

    public function __construct(
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
        private AuditTrail $audit,
        private SharedSession $session,
        private RequestStack $requests,
    ) {}

    #[\Override]
    public function find(int $actorId, string $tab = 'general', bool $https = false): AccountProfileState
    {
        $payload = $this->runWorker($actorId, 'find', ['tab' => $tab, 'https' => $https], $tab !== 'general');

        return AccountProfileState::fromArray($payload);
    }

    #[\Override]
    public function verifyPageToken(string $token, bool $https = false): bool
    {
        if ($token === '') {
            return false;
        }
        $snapshot = $this->session->read();
        $rawBag = is_array($snapshot['_csrf'] ?? null) ? $snapshot['_csrf'] : [];
        $tokens = [];
        foreach ($rawBag as $key => $val) {
            if (is_string($key) && is_string($val) && $val !== '') {
                $tokens[$key] = $val;
            }
        }
        if ($tokens === []) {
            return false;
        }

        $storage = new class ($tokens) implements TokenStorageInterface {
            /** @param array<string, string> $tokens */
            public function __construct(private array $tokens) {}

            #[\Override]
            public function getToken(string $tokenId): string
            {
                if (!isset($this->tokens[$tokenId])) {
                    throw new TokenNotFoundException();
                }

                return $this->tokens[$tokenId];
            }

            #[\Override]
            public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
            {
                $this->tokens[$tokenId] = $token;
            }

            #[\Override]
            public function removeToken(string $tokenId): ?string
            {
                $removed = $this->tokens[$tokenId] ?? null;
                unset($this->tokens[$tokenId]);

                return $removed;
            }

            #[\Override]
            public function hasToken(string $tokenId): bool
            {
                return isset($this->tokens[$tokenId]);
            }
        };

        $manager = new CsrfTokenManager(new UriSafeTokenGenerator(), $storage, $https ? 'https-' : '');

        return $manager->isTokenValid(new CsrfToken(self::PAGE_CSRF_ID, $token));
    }

    #[\Override]
    public function save(int $actorId, string $tab, string $fullName, string $emailAddress, array $settings): void
    {
        if (mb_strlen($fullName, 'UTF-8') > AccountProfileState::FULL_NAME_MAX_LENGTH) {
            throw new AccountProfileRejected(
                'Full Name must not exceed %max% characters.',
                'full_name',
                ['%max%' => AccountProfileState::FULL_NAME_MAX_LENGTH],
            );
        }
        if (mb_strlen($emailAddress, 'UTF-8') > AccountProfileState::EMAIL_MAX_LENGTH) {
            throw new AccountProfileRejected(
                'Email Address must not exceed %max% characters.',
                'email_address',
                ['%max%' => AccountProfileState::EMAIL_MAX_LENGTH],
            );
        }
        if ($emailAddress !== '' && filter_var($emailAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new AccountProfileRejected('Enter a valid Email Address.', 'email_address');
        }

        $this->audited($actorId, 'account_profile.save', [
            'tab' => $tab,
            'full_name' => $fullName,
            'email_address' => $emailAddress,
            'settings' => $settings,
        ]);
    }

    #[\Override]
    public function resetAll(int $actorId, string $tab): void
    {
        $this->audited($actorId, 'account_profile.reset_all', ['tab' => $tab]);
    }

    #[\Override]
    public function resetSetting(int $actorId, string $tab, string $settingName): void
    {
        if ($settingName === '' || $settingName === 'auth_credential_generation' || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $settingName) !== 1) {
            throw new AccountProfileRejected('Invalid user setting.');
        }

        $this->audited($actorId, 'account_profile.reset_setting', [
            'tab' => $tab,
            'name' => $settingName,
        ]);
    }

    #[\Override]
    public function updateSetting(int $actorId, string $tab, string $name, string $value): void
    {
        if ($name === '' || $name === 'auth_credential_generation' || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $name) !== 1) {
            throw new AccountProfileRejected('Invalid user setting.');
        }

        $this->audited($actorId, 'account_profile.update_setting', [
            'tab' => $tab,
            'name' => $name,
            'value' => $value,
        ]);
    }

    #[\Override]
    public function logoutEverywhere(int $actorId): bool
    {
        $snapshot = $this->session->read();
        $credential = is_string($snapshot['sess_user_credential'] ?? null) ? $snapshot['sess_user_credential'] : null;

        $correlationId = bin2hex(random_bytes(16));
        try {
            $result = $this->runWorker($actorId, 'logout_everywhere', ['credential' => $credential], true);
            $revoked = ($result['revoked'] ?? false) === true;
            $this->recordAudit(
                $correlationId,
                $actorId,
                'account_profile.logout_everywhere',
                $revoked ? AuditEvent::ALLOWED : AuditEvent::DENIED,
                $revoked ? AuditEvent::SUCCEEDED : AuditEvent::FAILED,
            );
            if ($revoked) {
                try {
                    $this->session->revoke();
                } catch (\Throwable) {
                }
            }

            return $revoked;
        } catch (\Throwable) {
            $this->recordAudit($correlationId, $actorId, 'account_profile.logout_everywhere', AuditEvent::ALLOWED, AuditEvent::FAILED);

            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    private function audited(int $actorId, string $auditAction, array $payload): void
    {
        $correlationId = bin2hex(random_bytes(16));
        $workerAction = match ($auditAction) {
            'account_profile.save' => 'save',
            'account_profile.reset_all' => 'reset_all',
            'account_profile.reset_setting' => 'reset_setting',
            'account_profile.update_setting' => 'update_setting',
            default => throw new \InvalidArgumentException('Unsupported profile operation.'),
        };

        try {
            $this->runWorker($actorId, $workerAction, $payload, true);
            $this->recordAudit($correlationId, $actorId, $auditAction, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
        } catch (AccountProfileRejected $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, AuditEvent::DENIED, AuditEvent::DENIED);
            throw $error;
        } catch (\Throwable $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, AuditEvent::ALLOWED, AuditEvent::FAILED);
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runWorker(int $actorId, string $action, array $payload, bool $write): array
    {
        $request = $this->requests->getCurrentRequest();
        $server = [];
        if ($request !== null) {
            foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT'] as $key) {
                $value = $request->server->get($key);
                if (is_string($value) && !str_contains($value, "\0")) {
                    $server[$key] = $value;
                }
            }
            $server['HTTPS'] = $request->isSecure() ? 'on' : 'off';
        }
        if (array_key_exists('https', $payload)) {
            $server['HTTPS'] = ($payload['https'] ?? false) === true ? 'on' : 'off';
        }

        $sessionId = '';
        $sessionPath = '';
        if ($write && $action !== 'logout_everywhere') {
            $snapshot = $this->session->read();
            $sessionActor = $snapshot['sess_user_id'] ?? null;
            $currentSessionId = session_id();
            if (($sessionActor === $actorId || $sessionActor === (string) $actorId) && $currentSessionId !== '') {
                $sessionId = $currentSessionId;
                $sessionPath = session_save_path();
            } elseif ($request !== null) {
                throw new \RuntimeException('Account session is unavailable.');
            }
        }

        $run = $this->worker->run(self::SCRIPT, self::MARKER, [
            'actor' => $actorId,
            'action' => $action,
            'database' => $write ? 'main' : 'web',
            'session_id' => $sessionId,
            'session_path' => $sessionPath,
            'server' => $server,
            'payload' => $payload,
        ], 30.0);

        /** @var array<string, mixed> $result */
        $result = $run['result'];
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if ($status === 'rejected') {
            $message = is_string($result['message'] ?? null) && $result['message'] !== ''
                ? $result['message']
                : 'Invalid profile settings.';
            $field = is_string($result['field'] ?? null) && $result['field'] !== '' ? $result['field'] : null;
            $parameters = [];
            if (is_array($result['parameters'] ?? null)) {
                foreach ($result['parameters'] as $k => $v) {
                    if (is_string($k) && (is_string($v) || is_int($v))) {
                        $parameters[$k] = $v;
                    }
                }
            }
            throw new AccountProfileRejected($message, $field, $parameters);
        }
        if (!$run['ok'] || $status !== 'ok') {
            throw new \RuntimeException('Account profile worker failed.');
        }

        return $result;
    }

    private function recordAudit(string $correlationId, int $actorId, string $action, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($correlationId, $actorId, $action, self::TARGET_TYPE, (string) $actorId, $decision, $outcome));
        } catch (\Throwable) {
        }
    }
}
