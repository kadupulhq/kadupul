<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateItemEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateItemEditorState;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateItemEditType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphTemplateItemEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const string UNAVAILABLE = 'Unable to load the Graph Template. Reload before retrying.';
    private const string NOT_FOUND = 'Graph Template item not found.';
    private const string TEMPLATE_NOT_FOUND = 'Graph Template not found.';
    private const string STALE = 'The items of the Graph Template changed since you opened this page. Reload before retrying.';

    #[Route('/templates/graphs/{id}/items/new', name: 'graph_template_item_create', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/graphs/{id}/items/{item}/edit', name: 'graph_template_item_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_10')]
    public function __invoke(int $id, Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateItemEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, int $item = 0): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $actor = $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($id > GraphTemplateSelection::ID_MAX) {
            return $this->text(self::TEMPLATE_NOT_FOUND, 404, $translator);
        }
        if ($item > GraphTemplateEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }

        $query = $request->query->all();
        $filter = null;
        if (array_key_exists('data_template_id', $query)) {
            try {
                $parsed = LegacyRequestId::parse($query['data_template_id'], 'Invalid Graph Template item request.', 10);
                if ($parsed > GraphTemplateSelection::ID_MAX) {
                    throw new \InvalidArgumentException();
                }
                $filter = $parsed;
            } catch (\InvalidArgumentException) {
                return $this->text('Invalid Graph Template item request.', 400, $translator);
            }
        }
        // When posting with a changed data_template_id filter, ensure all data sources remain offered so Symfony ChoiceType accepts task_item_id.
        if ($request->isMethod('POST')) {
            $filter = 0;
        }

        try {
            $state = GraphTemplateItemEditorState::fromArray($gateway->findItem($actor->id, $id, $item, $filter));
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphTemplateNotFound $error) {
            return $this->text($error->getMessage() === self::TEMPLATE_NOT_FOUND ? self::TEMPLATE_NOT_FOUND : self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $actionUrl = $item === 0
            ? $urls->generate('graph_template_item_create', ['id' => $id])
            : $urls->generate('graph_template_item_edit', ['id' => $id, 'item' => $item]);
        $form = $forms->create(GraphTemplateItemEditType::class, $state->formData(), [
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
                    $form->addError(new FormError($translator->trans('Invalid Graph Template item request.', [], self::DOMAIN)));
                } else {
                    try {
                        $gateway->saveItem($actor->id, $id, $item, $state->edit($data), $revision);

                        return new RedirectResponse($urls->generate('graph_template_edit', ['id' => $id, 'item' => 'saved']), 303, self::HEADERS);
                    } catch (GraphTemplateAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (GraphTemplateNotFound $error) {
                        return $this->text($error->getMessage() === self::TEMPLATE_NOT_FOUND ? self::TEMPLATE_NOT_FOUND : self::NOT_FOUND, 404, $translator);
                    } catch (GraphTemplateConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (GraphTemplateRejected $error) {
                        $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                        $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_item_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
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
