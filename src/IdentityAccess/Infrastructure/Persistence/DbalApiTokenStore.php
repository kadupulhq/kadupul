<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** user_api_token on the main database, so a token revoked there ends everywhere. */
final readonly class DbalApiTokenStore implements ApiTokenStore
{
    private const int TOUCH_SECONDS = 60;
    private const string COLUMNS = 'id, user_id, name, credential_generation, created, expires, last_used, revoked';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function add(int $userId, string $name, string $hash, CredentialGeneration $generation, int $now, int $expires, int $limit): int|ApiTokenRefusal
    {
        return $this->database->transactional(static function (Connection $database) use ($userId, $name, $hash, $generation, $now, $expires, $limit): int|ApiTokenRefusal {
            // The account row orders concurrent requests, so two cannot both pass the checks,
            // and an account that is disabled meanwhile gets no token after its others are revoked.
            $eligible = "SELECT id FROM user_auth WHERE id = ? AND enabled = 'on' AND COALESCE(locked, '') <> 'on' AND COALESCE(must_change_password, '') <> 'on' FOR UPDATE";
            if ($database->fetchOne($eligible, [$userId]) === false) {
                return ApiTokenRefusal::Account;
            }
            if ($database->fetchOne('SELECT id FROM user_api_token WHERE user_id = ? AND name = ? AND credential_generation = ? AND revoked IS NULL AND expires > ? LIMIT 1', [$userId, $name, $generation->toHex(), $now]) !== false) {
                return ApiTokenRefusal::NameTaken;
            }
            $usable = $database->fetchOne('SELECT COUNT(*) FROM user_api_token WHERE user_id = ? AND credential_generation = ? AND revoked IS NULL AND expires > ?', [$userId, $generation->toHex(), $now]);
            if (self::integer($usable) >= $limit) {
                return ApiTokenRefusal::Limit;
            }
            $database->insert('user_api_token', [
                'user_id' => $userId,
                'name' => $name,
                'token_hash' => $hash,
                'credential_generation' => $generation->toHex(),
                'created' => $now,
                'expires' => $expires,
            ]);

            return self::integer($database->lastInsertId());
        });
    }

    #[\Override]
    public function findByHash(string $hash): ?ApiToken
    {
        $row = $this->database->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM user_api_token WHERE token_hash = ?', [$hash]);

        return $row === false ? null : self::token($row);
    }

    #[\Override]
    public function forUser(int $userId, CredentialGeneration $generation): array
    {
        return array_map(self::token(...), $this->database->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM user_api_token WHERE user_id = ? AND credential_generation = ? AND revoked IS NULL ORDER BY created DESC, id DESC',
            [$userId, $generation->toHex()],
        ));
    }

    #[\Override]
    public function revoke(int $userId, int $tokenId, int $now): bool
    {
        return $this->database->executeStatement(
            'UPDATE user_api_token SET revoked = ? WHERE id = ? AND user_id = ? AND revoked IS NULL',
            [$now, $tokenId, $userId],
        ) === 1;
    }

    #[\Override]
    public function touch(int $tokenId, int $now): void
    {
        $this->database->executeStatement(
            'UPDATE user_api_token SET last_used = ? WHERE id = ? AND (last_used IS NULL OR last_used <= ?)',
            [$now, $tokenId, $now - self::TOUCH_SECONDS],
        );
    }

    /** @param array<string, mixed> $row */
    private static function token(array $row): ApiToken
    {
        $name = $row['name'] ?? null;
        $generation = $row['credential_generation'] ?? null;
        if (!is_string($name) || !is_string($generation)) {
            throw new \UnexpectedValueException('An API token column held an unexpected value.');
        }

        return new ApiToken(
            self::integer($row['id'] ?? null),
            self::integer($row['user_id'] ?? null),
            $name,
            CredentialGeneration::fromHex($generation),
            self::integer($row['created'] ?? null),
            self::integer($row['expires'] ?? null),
            isset($row['last_used']) ? self::integer($row['last_used']) : null,
            isset($row['revoked']) ? self::integer($row['revoked']) : null,
        );
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value) || is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('An API token column held an unexpected value.');
    }
}
