<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\AggregateTemplateEditing;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateTemplateEditType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateTemplateGraphTemplateType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The editor of an aggregate template of aggregate_templates.php. A new
 * template takes two native steps: choose the graph template (a plain GET
 * form), then edit what it aggregates. The list and its Delete selected stay
 * on their own pages. A request is refused for a missing session, a missing
 * realm, a malformed route, a bad form, a bad token or a value outside its
 * column before any worker saves; the only worker call before that is the
 * read that builds the form and checks a submission against its choices.
 */
final readonly class AggregateTemplateEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_template';
    private const string NOT_FOUND = 'Aggregate Template not found.';
    private const string STALE = 'The Aggregate Template changed since you opened this page. Reload before retrying.';

    #[Route('/templates/aggregates/new', name: 'aggregate_template_create', methods: ['GET', 'HEAD'])]
    #[Route('/templates/aggregates/new/{graphTemplateId}', name: 'aggregate_template_create_for', requirements: ['graphTemplateId' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/aggregates/{id}/edit', name: 'aggregate_template_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, AggregateTemplateEditorAccess $access, AggregateTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, int $id = 0, int $graphTemplateId = 0): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        // The route names the template (/{id}/edit), the graph template of a new one (/new/{id}), or neither (step 1).
        $state = $this->load($editing, $id, $graphTemplateId, $translator);
        if ($state instanceof Response) {
            return $state;
        }

        return $id === 0 && $graphTemplateId === 0
            ? $this->choose($state, $request, $forms, $twig, $urls)
            : $this->editor($id, $graphTemplateId, $state, $request, $editing, $forms, $twig, $urls, $translator);
    }

    /** Step 1 of a new template: a plain GET form that writes nothing. */
    private function choose(AggregateTemplateEditorState $state, Request $request, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls): Response
    {
        $form = $forms->create(AggregateTemplateGraphTemplateType::class, null, ['graph_templates' => $state->graphTemplates, 'action' => $urls->generate('aggregate_template_create')]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && !self::hasExtraData($form) && is_array($data = $form->getData()) && is_int($data['graph_template_id'] ?? null)) {
            return new RedirectResponse($urls->generate('aggregate_template_create_for', ['graphTemplateId' => $data['graph_template_id']]), 303, self::HEADERS);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_template_choose.html.twig', ['form' => $form->createView()]), $form->isSubmitted() ? 422 : 200, self::HEADERS);
    }

    private function editor(int $id, int $graphTemplateId, AggregateTemplateEditorState $state, Request $request, AggregateTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $form = $forms->create(AggregateTemplateEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $id === 0 ? $urls->generate('aggregate_template_create_for', ['graphTemplateId' => $graphTemplateId]) : $urls->generate('aggregate_template_edit', ['id' => $id]),
            'csrf_token_id' => $id === 0 ? 'aggregate_template_create' : 'aggregate_template_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if (self::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                $data = $form->getData();
                try {
                    $revision = is_string($data['revision'] ?? null) && $data['revision'] !== '' ? $data['revision'] : null;
                    $saved = $editing->save($id, $state->edit($data), $id === 0 ? null : $revision);

                    // Legacy returned to the editor after saving; a template nothing aggregates from has nothing to regenerate and is saved all the same.
                    return new RedirectResponse($urls->generate('aggregate_template_edit', ['id' => $saved->id, 'saved' => $saved->changed ? '1' : 'unchanged']), 303, self::HEADERS);
                } catch (AggregateTemplateAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (AggregateTemplateRejected $error) {
                    $this->target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (AggregateTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (AggregateTemplateNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (AggregateTemplateRegenerationFailed) {
                    // The worker rolled the save back with the push-out, so nothing was stored.
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The aggregate graphs could not be regenerated from the template, so nothing was saved. Try again.', [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }
        // Read without InputBag::get(), which throws on arrays.
        $saved = $request->query->all()['saved'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_template_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
            'saved' => in_array($saved, ['1', 'unchanged'], true) ? $saved : null,
        ]), $status, self::HEADERS);
    }

    /**
     * Refuses an id beyond the column before any worker, then reads the snapshot. The route has refused a missing session and realm first.
     *
     * @return AggregateTemplateEditorState|Response the state, or the refusal to answer with
     */
    private function load(AggregateTemplateEditing $editing, int $id, int $graphTemplateId, TranslatorInterface $translator): AggregateTemplateEditorState|Response
    {
        try {
            // The worker refuses an id beyond the column range, which no template or graph template can have.
            if ($id > AggregateTemplateEdit::ID_MAX || $graphTemplateId > AggregateTemplateEdit::ID_MAX) {
                throw new AggregateTemplateNotFound(self::NOT_FOUND);
            }

            return AggregateTemplateEditorState::fromArray($editing->find($id, $graphTemplateId));
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (AggregateTemplateNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    /** A worker that did not answer, or a main database a collector cannot reach: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the Aggregate Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /**
     * The form control a refusal concerns: a template setting, a graph configuration value, or the form itself.
     *
     * @param FormInterface<*> $form
     * @return FormInterface<*>
     */
    private function target(FormInterface $form, ?string $field): FormInterface
    {
        if ($field !== null && $form->has($field)) {
            return $form->get($field);
        }

        return $field !== null && $form->get('parameters')->has($field) ? $form->get('parameters')->get($field)->get('value') : $form;
    }

    /**
     * Whether the request carries a field the form did not offer, at any depth.
     *
     * @param FormInterface<*> $form
     */
    private static function hasExtraData(FormInterface $form): bool
    {
        foreach ($form->all() as $child) {
            if (self::hasExtraData($child)) {
                return true;
            }
        }

        return $form->getExtraData() !== [];
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
