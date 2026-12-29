<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Keeps each MCP session to the account that started it. The stored ID is made
 * from the client's ID and the account, so an ID from another account is simply
 * unknown, with the same answer as one that never existed.
 */
#[AsDecorator('mcp.server.kadupul.session.store', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class AccountSessionStore implements SessionStoreInterface
{
    public function __construct(private SessionStoreInterface $inner, private SecurityActor $actor) {}

    #[\Override]
    public function exists(Uuid $id): bool
    {
        return $this->inner->exists($this->own($id));
    }

    #[\Override]
    public function read(Uuid $id): string|false
    {
        return $this->inner->read($this->own($id));
    }

    #[\Override]
    public function write(Uuid $id, string $data): bool
    {
        return $this->inner->write($this->own($id), $data);
    }

    #[\Override]
    public function destroy(Uuid $id): bool
    {
        return $this->inner->destroy($this->own($id));
    }

    #[\Override]
    public function gc(): array
    {
        return $this->inner->gc();
    }

    private function own(Uuid $id): Uuid
    {
        $account = $this->actor->current() ?? throw new \LogicException('An MCP session needs a signed-in account.');

        return Uuid::v5($id, 'account:' . $account->id);
    }
}
