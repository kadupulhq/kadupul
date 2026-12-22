<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\GraphTemplateEditing;
use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateEditType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The editor of a graph template of graph_templates.php. The list and its bulk
 * actions stay on their own pages. A request is refused for a missing session, a
 * missing realm, a malformed route, a bad form, a bad token or a value outside
 * its column before any worker saves; the only worker call before that is the
 * read that builds the form and checks a submission against its choices.
 */
final readonly class GraphTemplateEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const string UNAVAILABLE = 'Unable to load the Graph Template. Reload before retrying.';
    private const string NOT_FOUND = 'Graph Template not found.';
    private const string STALE = 'The Graph Template changed since you opened this page. Reload before retrying.';

    #[Route('/templates/graphs/new', name: 'graph_template_create', methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/graphs/{id}/edit', name: 'graph_template_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, int $id = 0): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $state = $this->load($editing, $id, $translator);
        if ($state instanceof Response) {
            return $state;
        }
        $form = $forms->create(GraphTemplateEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $id === 0 ? $urls->generate('graph_template_create') : $urls->generate('graph_template_edit', ['id' => $id]),
            'csrf_token_id' => $id === 0 ? 'graph_template_create' : 'graph_template_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $revision = is_string($data['revision'] ?? null) && $data['revision'] !== '' ? $data['revision'] : null;
                    $saved = $editing->save($id, $state->edit($data), $id === 0 ? null : $revision);

                    // Legacy returned to the editor after saving.
                    return new RedirectResponse($urls->generate('graph_template_edit', ['id' => $saved->id, 'saved' => '1']), 303, self::HEADERS);
                } catch (GraphTemplateAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (GraphTemplateRejected $error) {
                    TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (GraphTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (GraphTemplateNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    // The worker saves and pushes out in one transaction, so an unknown outcome is not known to have stored nothing.
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }
        // Read without InputBag::get(), which throws on arrays.
        $query = $request->query->all();
        $saved = $query['saved'] ?? null;
        $notice = $query['item'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
            'saved' => $saved === '1',
            'item_notice' => in_array($notice, ['saved', 'moved', 'removed'], true) ? $notice : null,
        ]), $status, self::HEADERS);
    }

    /**
     * Refuses an id beyond the column before any worker, then reads the snapshot. The route has refused a missing session and realm first.
     *
     * @return GraphTemplateEditorState|Response the state, or the refusal to answer with
     */
    private function load(GraphTemplateEditing $editing, int $id, TranslatorInterface $translator): GraphTemplateEditorState|Response
    {
        try {
            // No template can have an id beyond its column.
            if ($id > GraphTemplateSelection::ID_MAX) {
                throw new GraphTemplateNotFound(self::NOT_FOUND);
            }

            return GraphTemplateEditorState::fromArray($editing->find($id));
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphTemplateNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    /** A worker that did not answer, or a main database a collector cannot reach: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
