<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tree item AJAX/node operations and available site, device and graph lookups.
 */
final readonly class TreeNodeController
{
    private const string CSRF_ID = 'graph_tree_node';

    #[Route(
        '/graphing/trees/nodes/{action}',
        name: 'graph_tree_node',
        requirements: ['action' => 'get_node|copy_node|create_node|delete_node|move_node|rename_node|get_host_sort|set_host_sort|get_branch_sort|set_branch_sort'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_4')]
    public function node(
        string $action,
        Request $request,
        ConsoleAccess $console,
        TreeAccess $access,
        TreeNodeEditor $editor,
        CsrfTokenManagerInterface $csrf,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        $nodeAction = TreeNodeAction::tryFrom($action);
        if ($nodeAction === null) {
            return new Response('', 404, TreeResponses::HEADERS);
        }
        $methods = $nodeAction->writes() ? ['POST'] : ['GET', 'HEAD'];
        if (!in_array($request->getRealMethod(), $methods, true)) {
            return new Response('', 405, TreeResponses::HEADERS + ['Allow' => implode(', ', $methods)]);
        }
        $fields = $nodeAction->writes() ? $request->request->all() : $request->query->all();
        if ($nodeAction->writes()) {
            $token = $fields['_token'] ?? $request->headers->get('X-CSRF-Token');
            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken(self::CSRF_ID, $token))) {
                return new Response($translator->trans('Access denied.', [], 'tree'), 403, TreeResponses::HEADERS);
            }
        }
        try {
            $body = TreeNodeOperation::execute($actor->id, $nodeAction, $fields, $editor);
        } catch (TreeAccessDenied $denied) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $denied->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response('', 400, TreeResponses::HEADERS);
        } catch (\Throwable) {
            return new Response('', 502, TreeResponses::HEADERS);
        }

        if ($request->isMethod('HEAD')) {
            return new Response('', 200, TreeResponses::HEADERS);
        }
        if ($nodeAction === TreeNodeAction::Copy && preg_match('/\Atbranch:[1-9][0-9]*\z/', $body) === 1) {
            return new Response($body, 200, TreeResponses::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        if (in_array($nodeAction, [TreeNodeAction::Copy, TreeNodeAction::Create, TreeNodeAction::Rename], true)) {
            $result = json_decode($body, true);
            if (!is_array($result) || !is_string($result['id'] ?? null)
                || ($nodeAction === TreeNodeAction::Rename ? $result['id'] !== ($fields['id'] ?? null) || ($result['result'] ?? null) !== 'true'
                    : preg_match('/\Atbranch:[1-9][0-9]*\z/', $result['id']) !== 1)
                || ($nodeAction === TreeNodeAction::Create && !is_string($result['text'] ?? null))) {
                return new Response('', 502, TreeResponses::HEADERS);
            }

            return JsonResponse::fromJsonString($body, 200, TreeResponses::HEADERS);
        }

        return new Response($body, 200, TreeResponses::HEADERS + [
            'Content-Type' => ($nodeAction === TreeNodeAction::Children ? 'text/html' : 'text/plain') . '; charset=UTF-8',
        ]);
    }

    #[Route(
        '/graphing/trees/available/{kind}',
        name: 'graph_tree_available',
        requirements: ['kind' => 'sites|hosts|graphs'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_4')]
    public function available(
        string $kind,
        Request $request,
        ConsoleAccess $console,
        TreeAccess $access,
        TreeNodeEditor $editor,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if (!in_array($request->getRealMethod(), ['GET', 'HEAD'], true)) {
            return new Response('', 405, TreeResponses::HEADERS + ['Allow' => 'GET, HEAD']);
        }
        $query = $request->query->all();
        $filter = $query['filter'] ?? '';
        $siteId = $query['site_id'] ?? '';
        $hostId = $query['host_id'] ?? '';
        if (!is_string($filter) || str_contains($filter, "\0") || !mb_check_encoding($filter, 'UTF-8') || mb_strlen($filter, 'UTF-8') > 255
            || !is_string($siteId) || !is_string($hostId)) {
            return new Response('', 400, TreeResponses::HEADERS);
        }
        try {
            $available = $editor->available($actor->id, $kind, $filter, $siteId, $hostId);
        } catch (TreeAccessDenied $denied) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $denied->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response('', 400, TreeResponses::HEADERS);
        } catch (\Throwable) {
            return new Response('', 502, TreeResponses::HEADERS);
        }

        return new Response($request->isMethod('HEAD') ? '' : $available['html'], 200, TreeResponses::HEADERS + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function authorize(ConsoleAccess $console, TreeAccess $access, TranslatorInterface $translator): Actor|Response
    {
        if ($console->consoleActor() === null) {
            return new Response($translator->trans('Access denied.', [], 'tree'), 401, TreeResponses::HEADERS);
        }
        try {
            return $access->authorize();
        } catch (TreeAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $error->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the tree. Reload before retrying.', [], 'tree'), 502, TreeResponses::HEADERS);
        }
    }
}
