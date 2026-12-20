<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphItemEditorState;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphItemEditType;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphItemEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const string UNAVAILABLE = 'Unable to load Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'Graph item not found.';
    private const string GRAPH_NOT_FOUND = 'Graph not found.';
    private const string STALE = 'The Graph changed since you opened this page. Reload before retrying.';

    #[Route('/graphing/graphs/{id}/items/new', name: 'graph_item_create', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/graphing/graphs/{id}/items/{item}/edit', name: 'graph_item_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function edit(
        int $id,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        int $item = 0,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $this->text(self::GRAPH_NOT_FOUND, 404, $translator);
        }
        if ($item > GraphEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $query = $request->query->all();
        $hostFilter = self::parseFilter($query['host_id'] ?? '-1');
        $dtFilter = self::parseFilter($query['data_template_id'] ?? '-1');
        if ($hostFilter === null || $dtFilter === null) {
            return $this->text('Invalid Graph item request.', 400, $translator);
        }
        if ($request->isMethod('POST')) {
            $hostFilter = -1;
            $dtFilter = -1;
        }

        try {
            $state = GraphItemEditorState::fromArray($gateway->findItem($actor->id, $id, $item, $hostFilter, $dtFilter));
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound $error) {
            return $this->text($error->getMessage() === self::GRAPH_NOT_FOUND ? self::GRAPH_NOT_FOUND : self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $actionUrl = $item === 0
            ? $urls->generate('graph_item_create', ['id' => $id])
            : $urls->generate('graph_item_edit', ['id' => $id, 'item' => $item]);
        $form = $forms->create(GraphItemEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $actionUrl,
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                $data = $form->getData();
                $revision = $data['revision'] ?? null;
                if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                    $form->addError(new FormError($translator->trans('Invalid Graph item request.', [], self::DOMAIN)));
                } else {
                    try {
                        $gateway->saveItem($actor->id, $id, $item, $state->payload($data), $revision);

                        return new RedirectResponse($urls->generate('graph_edit', ['id' => $id, 'saved' => 'item']), 303, self::HEADERS);
                    } catch (AggregateTemplateAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (GraphNotFound $error) {
                        return $this->text($error->getMessage() === self::GRAPH_NOT_FOUND ? self::GRAPH_NOT_FOUND : self::NOT_FOUND, 404, $translator);
                    } catch (GraphConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (GraphRejected $error) {
                        TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_item_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    #[Route('/graphing/graphs/{id}/items/{item}/move/{direction}', name: 'graph_item_move', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}', 'direction' => 'up|down'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function move(
        int $id,
        int $item,
        string $direction,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX || $item > GraphEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_item_move', $token))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid Graph item request.', 422, $translator);
        }
        try {
            $gateway->moveItem($actor->id, $id, $item, $direction, $revision);

            return new RedirectResponse($urls->generate('graph_edit', ['id' => $id]), 303, self::HEADERS);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (GraphConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    #[Route('/graphing/graphs/{id}/items/{item}/remove', name: 'graph_item_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function remove(
        int $id,
        int $item,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX || $item > GraphEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_item_remove', $token))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid Graph item request.', 422, $translator);
        }
        try {
            $gateway->removeItem($actor->id, $id, $item, $revision);

            return new RedirectResponse($urls->generate('graph_edit', ['id' => $id]), 303, self::HEADERS);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (GraphConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    #[Route('/graphing/graphs/items/data-sources', name: 'graph_item_data_sources', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function dataSources(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        $hostFilter = self::parseFilter($query['host_id'] ?? '-1');
        $dtFilter = self::parseFilter($query['data_template_id'] ?? '-1');
        $currentTask = self::parseNonNegative($query['task_item_id'] ?? '0');
        $origTask = self::parseNonNegative($query['_task_item_id'] ?? '0');
        if ($hostFilter === null || $dtFilter === null || $currentTask === null || $origTask === null) {
            return $this->text('Invalid Graph item request.', 400, $translator);
        }
        try {
            $options = $gateway->itemDataSources($actor->id, $hostFilter, $dtFilter, $currentTask > 0 ? $currentTask : $origTask);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $selected = $currentTask > 0 ? $currentTask : $origTask;
        $html = '';
        foreach ($options as $opt) {
            $sel = $opt['id'] === $selected ? ' selected' : '';
            $html .= '<option value="' . $opt['id'] . '"' . $sel . '>' . htmlspecialchars($opt['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</option>\n";
        }

        return new Response($request->isMethod('HEAD') ? '' : $html, 200, self::HEADERS + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function authorize(ConsoleAccess $console, AggregateTemplateEditorAccess $access, TranslatorInterface $translator): Actor|Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            return $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    private static function parseFilter(mixed $raw): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > GraphEdit::ID_MAX) {
            return null;
        }

        return (int) $raw;
    }

    private static function parseNonNegative(mixed $raw): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > GraphEdit::ROW_ID_MAX) {
            return null;
        }

        return (int) $raw;
    }

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
