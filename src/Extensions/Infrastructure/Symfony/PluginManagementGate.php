<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admits a console actor holding Plugin Management (realm 101) before any
 * plugin page reads plugin_config or starts a worker.
 */
final readonly class PluginManagementGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string REALM = 'KADUPUL_REALM_101';

    public function __construct(
        private ConsoleAccess $console,
        private AuthorizationCheckerInterface $authorization,
        private TranslatorInterface $translator,
    ) {}

    /** @return Actor|Response the admitted actor, or a 401 or 403 refusal */
    public function admit(): Actor|Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->refuse(401);
        }
        if (!$this->authorization->isGranted(self::REALM)) {
            return $this->refuse(403);
        }

        return $actor;
    }

    public function refuse(int $status): Response
    {
        return new Response($this->translator->trans('Access denied.', [], 'plugins'), $status, self::HEADERS);
    }

    public function message(string $key, int $status): Response
    {
        return new Response($this->translator->trans($key, [], 'plugins'), $status, self::HEADERS);
    }
}
