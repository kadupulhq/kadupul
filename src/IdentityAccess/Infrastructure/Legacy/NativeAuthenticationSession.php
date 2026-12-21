<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

final readonly class NativeAuthenticationSession
{
    public function __construct(private LegacyConfiguration $configuration, private DatabaseConnection $database) {}

    public function establish(int $user, Request $request, string $ip, string $credential): string
    {
        if ($user <= 0 || preg_match('/\A[a-f0-9]{64}\z/D', $credential) !== 1 || session_status() !== PHP_SESSION_NONE || headers_sent()) {
            throw new \RuntimeException('Authentication session cannot be established.');
        }
        $config = $this->configuration->values();
        $databaseSessions = ($config['database_sessions'] ?? null) === true;
        $length = (int) ini_get('session.sid_length');
        if ($length < 22 || $length > 256 || ($databaseSessions && $length > 32)) {
            throw new \RuntimeException('Configured authentication session ID exceeds storage capacity.');
        }
        $userAgent = is_string($_SERVER['HTTP_USER_AGENT'] ?? null) ? $_SERVER['HTTP_USER_AGENT'] : 'Unknown';
        $handler = $databaseSessions
            ? new AuthenticationDatabaseSessionHandler($this->database, $ip, $userAgent)
            : new AuthenticationFileSessionHandler();
        if (!session_set_save_handler($handler, true)) {
            throw new \RuntimeException('Authentication session storage is unavailable.');
        }
        $sessionName = $this->sessionName($config);
        $cookiePath = is_string($config['url_path'] ?? null) ? $config['url_path'] : '';
        $cookieDomain = is_string($config['cookie_domain'] ?? null) ? $config['cookie_domain'] : '';
        session_name($sessionName);
        $created = null;
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException('Authentication session operation failed.', 0, $severity, $file, $line);
        }, E_WARNING);
        try {
            if (!session_start(['use_strict_mode' => true, 'use_cookies' => false,
                'use_only_cookies' => true, 'use_trans_sid' => false,
                'cookie_httponly' => true, 'cookie_samesite' => 'Strict',
                'cookie_path' => $cookiePath, 'cookie_domain' => $cookieDomain,
                'cookie_secure' => SessionCookieSecurity::isSecure($request->isSecure())])) {
                throw new \RuntimeException('Authentication session could not be opened.');
            }
            $previous = session_id();
            // Drop anonymous credential/permission/CSRF caches at the boundary.
            $_SESSION = [];
            if (!session_regenerate_id(true) || session_id() === $previous) {
                throw new \RuntimeException('Authentication session could not be rotated.');
            }
            $rotated = session_id();
            if ($rotated === false || $rotated === '') {
                throw new \RuntimeException('Authentication session could not be rotated.');
            }
            $created = $rotated;
            $_SESSION = ['sess_user_id' => $user, 'sess_user_credential' => $credential, 'cacti_cwd' => $config['root'] ?? null];
            session_write_close();
            if (session_status() !== PHP_SESSION_NONE || !$handler->written) {
                throw new \RuntimeException('Authentication session was not persisted.');
            }
            return $created;
        } catch (\Throwable $failure) {
            try {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION = [];
                    if (!session_destroy()) {
                        throw new \RuntimeException('Failed authentication session cleanup.', 0, $failure);
                    }
                } elseif ($created !== null) {
                    $this->revoke($created, $request);
                }
            } finally {
                $this->expireCookie($request);
            }
            throw $failure;
        } finally {
            restore_error_handler();
        }
    }

    /** Expose the credential only after the transaction and audit are confirmed. */
    public function publish(string $id, Request $request): void
    {
        if (session_status() !== PHP_SESSION_NONE || session_id() !== $id || preg_match('/\A[a-zA-Z0-9,-]{22,256}\z/D', $id) !== 1 || headers_sent()) {
            throw new \RuntimeException('Authentication cookie cannot be published.');
        }
        $config = $this->configuration->values();
        $cookiePath = is_string($config['url_path'] ?? null) ? $config['url_path'] : '';
        $cookieDomain = is_string($config['cookie_domain'] ?? null) ? $config['cookie_domain'] : '';
        if (!setcookie($this->sessionName($config), $id, ['path' => $cookiePath, 'domain' => $cookieDomain, 'secure' => SessionCookieSecurity::isSecure($request->isSecure()), 'httponly' => true, 'samesite' => 'Strict'])) {
            throw new \RuntimeException('Authentication cookie publication was not confirmed.');
        }
    }

    public function revoke(string $id, Request $request): void
    {
        $config = $this->configuration->values();
        try {
            if (($config['database_sessions'] ?? null) === true) {
                BrowserAuthenticationSql::execute($this->database->get(), 'DELETE FROM sessions WHERE id = ?', [$id]);
            } else {
                if (session_status() !== PHP_SESSION_NONE || session_id() !== $id) {
                    throw new \RuntimeException('Unexpected authentication session during cleanup.');
                }
                if (!session_start(['use_cookies' => false]) || !session_destroy()) {
                    throw new \RuntimeException('Failed authentication session cleanup.');
                }
            }
        } finally {
            $this->expireCookie($request);
        }
    }

    private function expireCookie(Request $request): void
    {
        $config = $this->configuration->values();
        $cookiePath = is_string($config['url_path'] ?? null) ? $config['url_path'] : '';
        $cookieDomain = is_string($config['cookie_domain'] ?? null) ? $config['cookie_domain'] : '';
        if (!setcookie($this->sessionName($config), '', ['expires' => time() - 3600, 'path' => $cookiePath, 'domain' => $cookieDomain, 'secure' => SessionCookieSecurity::isSecure($request->isSecure()), 'httponly' => true, 'samesite' => 'Strict'])) {
            throw new \RuntimeException('Failed authentication cookie cleanup.');
        }
    }

    /** @param array<mixed> $config */
    private function sessionName(array $config): string
    {
        $name = $config['session_name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new \RuntimeException('Authentication session name is not configured.');
        }
        return $name;
    }
}
