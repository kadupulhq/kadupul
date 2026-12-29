<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Keeps each MCP session to the account that started it. The stored key is made
 * from the client's ID and the account, so an ID from another account is simply
 * unknown, with the same answer as one that never existed.
 *
 * The bundle's own cache store needs psr/simple-cache, which is not installed.
 */
final readonly class AccountSessionStore implements SessionStoreInterface
{
    private const int LIFETIME_SECONDS = 3600;

    public function __construct(
        #[Autowire(service: 'cache.mcp_sessions')]
        private AdapterInterface&PruneableInterface $sessions,
        private SecurityActor $actor,
    ) {}

    #[\Override]
    public function exists(Uuid $id): bool
    {
        return $this->sessions->hasItem($this->key($id));
    }

    #[\Override]
    public function read(Uuid $id): string|false
    {
        $data = $this->sessions->getItem($this->key($id))->get();

        return is_string($data) ? $data : false;
    }

    /** Each request writes its session, which starts its hour again. */
    #[\Override]
    public function write(Uuid $id, string $data): bool
    {
        return $this->sessions->save($this->sessions->getItem($this->key($id))->set($data)->expiresAfter(self::LIFETIME_SECONDS));
    }

    #[\Override]
    public function destroy(Uuid $id): bool
    {
        return $this->sessions->deleteItem($this->key($id));
    }

    /** The SDK calls this on one request in a hundred. */
    #[\Override]
    public function gc(): array
    {
        $this->sessions->prune();

        // The pool does not say which sessions it removed. The SDK only logs them.
        return [];
    }

    private function key(Uuid $id): string
    {
        $account = $this->actor->current() ?? throw new \LogicException('An MCP session needs a signed-in account.');

        return hash('sha256', 'account:' . $account->id . ':' . $id->toRfc4122());
    }
}
