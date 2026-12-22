<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalResponses;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sends an old user_admin.php or user_group_admin.php link to its Symfony page. It never changes anything. */
abstract readonly class LegacyPrincipalController
{
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];

    public function __construct(private ConsoleAccess $console, private PrincipalResponses $responses) {}

    /**
     * @param string $editAction the old page's action that opens its editor
     * @param array<string, string> $sortAliases the old sort column names, by the column they sort now
     */
    protected function forward(Request $request, PrincipalKind $kind, string $editAction, array $sortAliases): Response
    {
        if ($this->console->consoleActor() === null) {
            return $this->responses->text($kind, 'Access denied.', 401);
        }
        if ($request->isMethod('POST')) {
            return $this->responses->text($kind, $kind->message('expired_form'), 409);
        }

        $query = $request->query->all();
        if (isset($query['update_policy'])) {
            return $this->responses->text($kind, 'State-changing actions require POST.', 405, headers: ['Allow' => 'GET, HEAD']);
        }

        try {
            return match ($query['action'] ?? '') {
                '', 'list' => $this->responses->redirect($kind->listRoute(), LegacyListLinks::listQuery($kind->listScreen(), $query, self::LIST_KEYS, $sortAliases), 302),
                $editAction => $this->editor($kind, $query),
                default => is_string($query['action'])
                    ? $this->responses->text($kind, $kind->message('use_current_forms'), 405, headers: ['Allow' => 'GET, HEAD'])
                    : $this->responses->text($kind, $kind->message('invalid_link'), 400),
            };
        } catch (\InvalidArgumentException) {
            return $this->responses->text($kind, $kind->message('invalid_link'), 400);
        }
    }

    /** @param array<mixed> $query */
    private function editor(PrincipalKind $kind, array $query): Response
    {
        $id = LegacyListLinks::id($query['id'] ?? '', $kind->maxId());
        if ($id === 0) {
            return $this->responses->redirect($kind->id('create'), [], 302);
        }
        $tab = $query['tab'] ?? null;
        if ($tab !== null && (!is_string($tab) || !$kind->hasTab($tab))) {
            return $this->responses->text($kind, $kind->message('invalid_tab'), 400);
        }

        return $this->responses->redirect($kind->id('edit'), ['id' => $id] + ($tab === null ? [] : ['tab' => $tab]), 302);
    }
}
