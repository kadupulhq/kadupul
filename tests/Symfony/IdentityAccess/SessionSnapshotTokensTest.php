<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Infrastructure\Legacy\SessionSnapshotTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;

final class SessionSnapshotTokensTest extends TestCase
{
    private const array TOKENS = ['page' => 'stored', 'blank' => '', 'list' => ['stored']];

    public function testOnlyAStoredTokenIsFound(): void
    {
        $tokens = new SessionSnapshotTokens(self::TOKENS);
        self::assertTrue($tokens->hasToken('page'));
        self::assertSame('stored', $tokens->getToken('page'));
        foreach (['blank', 'list', 'missing'] as $id) {
            self::assertFalse($tokens->hasToken($id), $id);
            try {
                $tokens->getToken($id);
                self::fail('A token was found: ' . $id);
            } catch (TokenNotFoundException) {
            }
        }
    }

    /** @return iterable<string, array{\Closure(SessionSnapshotTokens): mixed}> */
    public static function changes(): iterable
    {
        yield 'set' => [static fn(SessionSnapshotTokens $tokens) => $tokens->setToken('page', 'other')];
        yield 'remove' => [static fn(SessionSnapshotTokens $tokens) => $tokens->removeToken('page')];
    }

    /**
     * The session is closed: a change that seemed to work would be lost.
     *
     * @param \Closure(SessionSnapshotTokens): mixed $change
     */
    #[DataProvider('changes')]
    public function testATokenIsNeverChanged(\Closure $change): void
    {
        $tokens = new SessionSnapshotTokens(self::TOKENS);
        try {
            $change($tokens);
            self::fail('The snapshot was changed.');
        } catch (\LogicException $error) {
            self::assertSame('A session snapshot is read-only.', $error->getMessage());
        }
        self::assertSame('stored', $tokens->getToken('page'));
    }
}
