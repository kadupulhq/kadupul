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
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateTemplateActionType;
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
 * Confirms, then applies, Delete on the aggregate templates selected on the
 * list. One confirmation and one worker call cover the whole selection. The
 * selection and the CSRF token are checked before any write; the only worker
 * call before that is the read that builds the page.
 */
final readonly class AggregateTemplateActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_template';
    private const string INVALID = 'Invalid Aggregate Template selection.';

    #[Route('/templates/aggregates/actions/{operation}', name: 'aggregate_template_action', requirements: ['operation' => 'delete'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, AggregateTemplateEditorAccess $access, AggregateTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        try {
            $ids = TemplateSelectionForm::ids($request->query->all()['ids'] ?? null, 'Select at least one Aggregate Template.', 'Select at most 100 Aggregate Templates at a time.', self::INVALID, AggregateTemplateSelection::validateIds(...));
            $selected = $editing->select($ids);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($error->getMessage(), 400, $translator);
        } catch (AggregateTemplateNotFound) {
            return $this->message('One or more selected Aggregate Templates no longer exist.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $form = $forms->create(AggregateTemplateActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column($selected, 'revision', 'id'), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], ['action' => $urls->generate('aggregate_template_action', ['operation' => $operation, 'ids' => $ids])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $editing->delete(new AggregateTemplateSelection(TemplateSelectionForm::revisions($ids, TemplateSelectionForm::field($data, 'selection'), TemplateSelectionForm::field($data, 'revisions'), self::INVALID)));

                    return new RedirectResponse($urls->generate('admin_aggregate_templates'), 303, self::HEADERS);
                } catch (AggregateTemplateAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (AggregateTemplateNotFound) {
                    return $this->message('One or more selected Aggregate Templates no longer exist.', 404, $translator);
                } catch (AggregateTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The selected Aggregate Templates changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (\InvalidArgumentException) {
                    $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Delete outcome is uncertain. Check the Aggregate Template list before retrying.', [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_template_action.html.twig', [
            'templates' => $selected, 'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /** A worker that did not answer, on a read: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the selected Aggregate Templates. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }
}
