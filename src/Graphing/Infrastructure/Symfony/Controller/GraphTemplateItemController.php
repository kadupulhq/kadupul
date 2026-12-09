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
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateItemMoveType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateItemRemovalType;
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
 * Moves and removes the items of a graph template that graph_templates_items.php moved and removed. A request is
 * refused for a missing session, a missing realm, a malformed route, a bad form or a bad token before any worker
 * writes; the only worker call before that is the read that builds the confirmation of a removal. The worker rechecks
 * the realms, the revision of the template's items and that the item is the template's own.
 */
final readonly class GraphTemplateItemController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const string INVALID = 'Invalid Graph Template item request.';
    private const string NOT_FOUND = 'Graph Template item not found.';
    private const string TEMPLATE_NOT_FOUND = 'Graph Template not found.';
    private const string STALE = 'The items of the Graph Template changed since you opened this page. Reload before retrying.';

    /** One button of the items table posts the revision of the items and the item to move up or down. */
    #[Route('/templates/graphs/{id}/items/move', name: 'graph_template_item_move', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function move(int $id, Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateEditing $editing, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        // No template can have an id beyond its column.
        if ($id > GraphTemplateSelection::ID_MAX) {
            return $this->text(self::TEMPLATE_NOT_FOUND, 404, $translator);
        }
        $form = $forms->create(GraphTemplateItemMoveType::class, null, ['action' => $urls->generate('graph_template_item_move', ['id' => $id])]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid() || TemplateEditorForm::hasExtraData($form)) {
            return $this->text(self::INVALID, 422, $translator);
        }
        $data = $form->getData();
        $up = $data['moveUp'] ?? null;
        $down = $data['moveDown'] ?? null;
        $revision = $data['revision'] ?? null;
        // Exactly one button was pressed, it names an item, and the revision is one the worker issues.
        $moved = ($up === null) !== ($down === null) ? ($up ?? $down) : null;
        if (!is_string($moved) || !self::isItemId($moved) || !is_string($revision) || !self::isRevision($revision)) {
            return $this->text(self::INVALID, 400, $translator);
        }
        try {
            $up === null ? $editing->moveItemDown($id, (int) $moved, $revision) : $editing->moveItemUp($id, (int) $moved, $revision);

            return new RedirectResponse($urls->generate('graph_template_edit', ['id' => $id, 'item' => 'moved']), 303, self::HEADERS);
        } catch (\Throwable $error) {
            return $this->failure($error, 'Move outcome is uncertain. Reload before retrying.', $translator);
        }
    }

    /** Confirms, then removes, one item with its copies in the graphs and the graph item inputs that name it alone. */
    #[Route('/templates/graphs/{id}/items/{item}/remove', name: 'graph_template_item_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function remove(int $id, int $item, Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($id > GraphTemplateSelection::ID_MAX || $item > GraphTemplateEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        try {
            $state = GraphTemplateEditorState::fromArray($editing->find($id));
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphTemplateNotFound) {
            return $this->text(self::TEMPLATE_NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $position = array_search($item, array_column($state->items, 'id'), true);
        if ($state->template === null || !is_int($position)) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $form = $forms->create(GraphTemplateItemRemovalType::class, ['revision' => $state->itemsRevision], ['action' => $urls->generate('graph_template_item_remove', ['id' => $id, 'item' => $item])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            $revision = $form->isValid() ? ($form->getData()['revision'] ?? null) : null;
            if ($form->isValid() && (!is_string($revision) || !self::isRevision($revision))) {
                $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
            } elseif (is_string($revision)) {
                // Only a valid form yields a revision, and the branch above has refused one the worker does not issue.
                try {
                    $editing->removeItem($id, $item, $revision);

                    return new RedirectResponse($urls->generate('graph_template_edit', ['id' => $id, 'item' => 'removed']), 303, self::HEADERS);
                } catch (GraphTemplateAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (GraphTemplateNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (GraphTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (GraphTemplateRejected $error) {
                    $form->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (\Throwable) {
                    // The worker removes the item, its copies and its inputs in one transaction, so an unknown outcome is not known to have kept them.
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Remove outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_item_remove.html.twig', [
            'template' => $state->template,
            'item' => $state->items[$position],
            'number' => $position + 1,
            'form' => $form->createView(),
            'cancel_url' => $urls->generate('graph_template_edit', ['id' => $id]),
        ]), $status, self::HEADERS);
    }

    /** The answer to a refused or failed worker call of a move. */
    private function failure(\Throwable $error, string $uncertain, TranslatorInterface $translator): Response
    {
        return match (true) {
            $error instanceof GraphTemplateAccessDenied => $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator),
            $error instanceof GraphTemplateNotFound => $this->text(self::NOT_FOUND, 404, $translator),
            $error instanceof GraphTemplateConflict => $this->text(self::STALE, 409, $translator),
            $error instanceof GraphTemplateRejected => $this->text($error->getMessage(), 422, $translator, $error->parameters),
            // The worker moves the item and carries the sequence to the graphs in one transaction, so an unknown outcome is not known to have changed nothing.
            default => $this->text($uncertain, 502, $translator),
        };
    }

    private static function isItemId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1 && (int) $value <= GraphTemplateEdit::ROW_ID_MAX;
    }

    private static function isRevision(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    /** @param array<string, string> $parameters */
    private function text(string $message, int $status, TranslatorInterface $translator, array $parameters = []): Response
    {
        return new Response($translator->trans($message, $parameters, self::DOMAIN), $status, self::HEADERS);
    }

    /** A worker that did not answer, or a main database a collector cannot reach: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the Graph Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }
}
