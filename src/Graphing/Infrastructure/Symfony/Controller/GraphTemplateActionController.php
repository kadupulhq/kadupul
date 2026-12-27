<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\GraphTemplateEditing;
use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateResizeDefaults;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateActionType;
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
 * Confirms, then applies, Delete, Duplicate, Change Settings, Full Sync or Quick Sync on the
 * graph templates selected on the list. One confirmation and one worker call cover the whole
 * selection. The selection and the CSRF token are checked before any write; the only worker
 * call before that is the read that builds the page. The old list let no template that a graph
 * uses be selected for Delete, so a selection with one is refused here before any write.
 */
final readonly class GraphTemplateActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const string INVALID = 'Invalid Graph Template selection.';

    #[Route('/templates/graphs/actions/{operation}', name: 'graph_template_action', requirements: ['operation' => 'delete|duplicate|resize|sync|quick-sync'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateEditing $editing, GraphTemplateResizeDefaults $defaults, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $read = $this->read($request, $editing, $translator);
        if ($read instanceof Response) {
            return $read;
        }
        [$ids, $selected] = $read;
        try {
            $start = $operation === 'resize' ? $defaults->read() : [];
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $form = $forms->create(GraphTemplateActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column($selected, 'revision', 'id'), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + match ($operation) {
            'duplicate' => ['title_format' => GraphTemplateSelection::TITLE_FORMAT],
            'resize' => ['graph_height' => $start['height'] ?? '', 'graph_width' => $start['width'] ?? '', 'image_format_id' => $start['image_format'] ?? ''],
            default => [],
        }, [
            'operation' => $operation,
            'action' => $urls->generate('graph_template_action', ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);
        // A template a graph uses is not deleted; the old list left such a template unselectable.
        $used = $operation === 'delete' && array_sum(array_column($selected, 'graphs')) > 0;
        $status = $request->isMethod('POST') ? 422 : 200;
        // A submission for such a selection is refused with the page that explains it, before any write.
        if ($form->isSubmitted() && !$used) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $result = $this->apply($operation, $form->getData(), $ids, $editing);

                    // A sync's outcome is shown by a page a refresh can safely repeat; a POST must not run the sync again.
                    return new RedirectResponse($result === null ? $urls->generate('admin_graph_templates') : $urls->generate('graph_template_sync_result', [
                        'mode' => $operation === 'quick-sync' ? 'quick' : 'full',
                        'repairs' => array_column($result, 'repairs', 'id'),
                    ]), 303, self::HEADERS);
                } catch (GraphTemplateAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (GraphTemplateNotFound) {
                    return $this->message('One or more selected Graph Templates no longer exist.', 404, $translator);
                } catch (GraphTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The selected Graph Templates changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (GraphTemplateRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (\InvalidArgumentException) {
                    $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError(match ($operation) {
                        'duplicate' => $translator->trans('Duplicate outcome is uncertain. Check the Graph Template list before retrying.', [], self::DOMAIN),
                        'resize' => $translator->trans('Change Settings outcome is uncertain. Check the Graph Template list before retrying.', [], self::DOMAIN),
                        'sync', 'quick-sync' => $translator->trans('Sync outcome is uncertain. Check the Graphs before retrying.', [], self::DOMAIN),
                        default => $translator->trans('Delete outcome is uncertain. Check the Graph Template list before retrying.', [], self::DOMAIN),
                    }));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_action.html.twig', [
            'operation' => $operation, 'templates' => $selected, 'form' => $form->createView(), 'used' => $used,
        ]), $status, self::HEADERS);
    }

    /** What a sync did to each template, drawn from the redirect that follows it; the names are read again, so only the counts come from the URL. */
    #[Route('/templates/graphs/actions/sync-result', name: 'graph_template_sync_result', methods: ['GET', 'HEAD'])]
    public function result(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateEditing $editing, Environment $twig, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $query = $request->query->all();
        $counts = $query['repairs'] ?? null;
        $mode = $query['mode'] ?? null;
        $valid = is_array($counts) && in_array($mode, ['quick', 'full'], true);
        // The repair count of each template id, kept only when every count is a plain number.
        $repairs = [];
        foreach ($valid ? $counts : [] as $id => $count) {
            $valid = $valid && is_string($count) && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/D', $count) === 1;
            if ($valid) {
                $repairs[$id] = (int) $count;
            }
        }
        if (!$valid) {
            return $this->message(self::INVALID, 400, $translator);
        }
        $read = $this->read($request, $editing, $translator, array_map(strval(...), array_keys($repairs)));
        if ($read instanceof Response) {
            return $read;
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_sync_result.html.twig', [
            'operation' => $mode === 'quick' ? 'quick-sync' : 'sync',
            'templates' => array_map(static fn(array $template): array => ['id' => $template['id'], 'name' => $template['name'], 'repairs' => $repairs[$template['id']]], $read[1]),
        ]), 200, self::HEADERS);
    }

    /**
     * The selection of the query string (or $raw) and the one worker read of the page, after the entry point's session and realm checks.
     *
     * @param ?list<string> $raw the ids when the request does not carry ids[]
     * @return Response|array{list<int>, list<array{id: int, name: string, graphs: int, revision: string}>}
     */
    private function read(Request $request, GraphTemplateEditing $editing, TranslatorInterface $translator, ?array $raw = null): Response|array
    {
        try {
            $ids = TemplateSelectionForm::ids($raw ?? $request->query->all()['ids'] ?? null, 'Select at least one Graph Template.', 'Select at most 100 Graph Templates at a time.', self::INVALID, GraphTemplateSelection::validateIds(...));

            return [$ids, $editing->select($ids)];
        } catch (GraphTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($error->getMessage(), 400, $translator);
        } catch (GraphTemplateNotFound) {
            return $this->message('One or more selected Graph Templates no longer exist.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    /**
     * Runs the operation of a valid form on the one selection.
     *
     * @param array<mixed> $data
     * @param list<int> $ids
     * @return list<array{id: int, name: string, repairs: int}>|null the repairs of a sync, null for an operation that reports none
     */
    private function apply(string $operation, array $data, array $ids, GraphTemplateEditing $editing): ?array
    {
        $selection = new GraphTemplateSelection(TemplateSelectionForm::revisions($ids, TemplateSelectionForm::field($data, 'selection'), TemplateSelectionForm::field($data, 'revisions'), self::INVALID));
        switch ($operation) {
            case 'sync':
            case 'quick-sync':
                return $editing->sync($selection, $operation === 'quick-sync');
            case 'duplicate':
                $editing->duplicate($selection, TemplateSelectionForm::field($data, 'title_format'));
                break;
            case 'resize':
                $editing->resize($selection, GraphTemplateResize::fromForm(TemplateSelectionForm::field($data, 'graph_width'), TemplateSelectionForm::field($data, 'graph_height'), TemplateSelectionForm::field($data, 'image_format_id')));
                break;
            default:
                $editing->delete($selection);
        }

        return null;
    }

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /** A worker that did not answer, on a read: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the selected Graph Templates. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }
}
