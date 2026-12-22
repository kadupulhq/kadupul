<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\PageTokenVerifier;
use Kadupul\IdentityAccess\Application\Port\PrincipalEditorGateway;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalResponses;
use Kadupul\IdentityAccess\Infrastructure\Symfony\SubmittedValue;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends an old user_admin.php or user_group_admin.php link to its Symfony page.
 * The only form it still accepts is a plugin's own, which goes to the plugin's save hook.
 */
abstract readonly class LegacyPrincipalController
{
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];

    /** The fields that named the built-in forms of both old pages. */
    private const array BUILT_IN_FORMS = [
        'save_component_user' => true, 'save_component_group' => true, 'save_component_realm_perms' => true,
        'save_component_graph_perms' => true, 'save_component_graph_settings' => true, 'update_policy' => true,
    ];
    private const int MAX_FORM_BYTES = 100_000;
    private const int MAX_FORM_DEPTH = 10;

    public function __construct(private ConsoleAccess $console, private PrincipalResponses $responses, private PageTokenVerifier $pageTokens) {}

    /**
     * @param string $editAction the old page's action that opens its editor
     * @param array<string, string> $sortAliases the old sort column names, by the column they sort now
     */
    protected function forward(Request $request, PrincipalEditorGateway $gateway, PrincipalKind $kind, string $editAction, array $sortAliases): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->responses->text($kind, 'Access denied.', 401);
        }
        if ($request->isMethod('POST')) {
            return $this->submit($request, $gateway, $kind, $actor->id);
        }

        $query = $request->query->all();
        if (isset($query['update_policy'])) {
            return $this->responses->text($kind, 'State-changing actions require POST.', 405, headers: ['Allow' => 'GET, HEAD']);
        }

        try {
            return match ($query['action'] ?? '') {
                '', 'list' => $this->responses->redirect($kind->listRoute(), LegacyListLinks::listQuery($kind->listScreen(), $query, [...self::LIST_KEYS, ...array_keys($kind->listScreen()->extraFilters())], $sortAliases), 302),
                $editAction => $this->editor($kind, $query),
                default => is_string($query['action'])
                    ? $this->responses->text($kind, $kind->message('use_current_forms'), 405, headers: ['Allow' => 'GET, HEAD'])
                    : $this->responses->text($kind, $kind->message('invalid_link'), 400),
            };
        } catch (\InvalidArgumentException) {
            return $this->responses->text($kind, $kind->message('invalid_link'), 400);
        }
    }

    /** The old page gave a save that named none of its own forms to its save hook, and then opened the editor. */
    private function submit(Request $request, PrincipalEditorGateway $gateway, PrincipalKind $kind, int $actorId): Response
    {
        $query = $request->query->all();
        $post = $request->request->all();
        $submitted = array_replace($query, $post);
        if (($submitted['action'] ?? null) !== 'save' || array_intersect_key(self::BUILT_IN_FORMS, $submitted) !== []) {
            return $this->responses->text($kind, $kind->message('expired_form'), 409);
        }
        $token = SubmittedValue::pageToken($request);
        if ($token === null || !$this->pageTokens->isValid($token, $request->isSecure())) {
            return $this->responses->text($kind, 'The form token is invalid. Reload the page and try again.', 403);
        }
        unset($post['_csrf_token'], $post['__csrf_magic']);
        $encoded = json_encode([$query, $post], depth: self::MAX_FORM_DEPTH);
        if ($encoded === false || strlen($encoded) > self::MAX_FORM_BYTES) {
            return $this->responses->text($kind, $kind->message('invalid_submission'), 400);
        }

        try {
            $id = LegacyListLinks::id($submitted['id'] ?? '', $kind->maxId());
        } catch (\InvalidArgumentException) {
            return $this->responses->text($kind, $kind->message('invalid_submission'), 400);
        }
        try {
            $gateway->submitPluginForm($actorId, $id, $query, $post);
        } catch (EditRejected $error) {
            return $this->responses->text($kind, $error->getMessage(), 422, $error->parameters);
        } catch (\Throwable) {
            return $this->responses->text($kind, 'Save outcome is uncertain. Reload before retrying.', 502);
        }

        return $id === 0
            ? $this->responses->redirect($kind->id('create'), [], 303)
            : $this->responses->redirect($kind->id('edit'), ['id' => $id], 303);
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
