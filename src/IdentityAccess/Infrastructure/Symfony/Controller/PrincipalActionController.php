<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\EditConflict;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Domain\EditTargetNotFound;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalResponses;
use Kadupul\Navigation\Contract\Administration\ListSelection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The confirm-then-apply flow of a bulk action on the selected users or user
 * groups. A GET shows the selection with each row's revision; the POST applies
 * the action to exactly those revisions. The route and its realm stay on each
 * concrete action, where the entry-point classifier reads them.
 *
 * @template TSelection of array<string, mixed>
 * @template TOptions of array<string, int|string>
 */
abstract readonly class PrincipalActionController
{
    public function __construct(private ConsoleAccess $console, private PrincipalResponses $responses) {}

    abstract protected function kind(): PrincipalKind;

    /**
     * @param TSelection $selection
     * @return TOptions the action's own fields before anything is submitted
     */
    abstract protected function defaultOptions(array $selection): array;

    /**
     * @param array<mixed> $post
     * @return TOptions|null the action's own fields as submitted, or null when one is malformed
     */
    abstract protected function submittedOptions(array $post): ?array;

    /**
     * @param \Closure(int, list<int>): TSelection $select what the page shows of the selected rows
     * @param \Closure(int, array<int, string>, TOptions): list<array{id: int, name: string, message: string}> $apply returns the rows it skipped, which the page then names
     * @param string|null $single the refusal of a selection of several rows, for an action on one
     */
    protected function confirm(Request $request, string $operation, \Closure $select, \Closure $apply, ?string $single = null): Response
    {
        $kind = $this->kind();
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->responses->text($kind, 'Access denied.', 401);
        }

        $query = $request->query->all();
        $ids = ListSelection::ids(
            $request->isMethod('POST') ? ($request->request->all()['ids'] ?? null) : ($query['ids'] ?? $query['id'] ?? null),
            $kind->maxId(),
        );
        if ($ids === null || $ids === []) {
            return $this->responses->text($kind, $kind->message('nothing_selected'), 400);
        }
        if (count($ids) > $kind->maxSelection()) {
            return $this->responses->text($kind, 'Select up to %count% rows at a time.', 400, ['%count%' => $kind->maxSelection()]);
        }
        if ($single !== null && count($ids) > 1) {
            return $this->responses->text($kind, $single, 400);
        }

        try {
            $selection = $select($actor->id, $ids);
        } catch (EditTargetNotFound) {
            return $this->responses->text($kind, $kind->message('selected_not_found'), 404);
        } catch (EditRejected $error) {
            return $this->responses->text($kind, $error->getMessage(), 400, $error->parameters);
        } catch (\Throwable) {
            return $this->responses->unavailable($kind, $kind->message('list_unavailable'));
        }

        $status = 200;
        $errorMessage = null;
        $skipped = [];
        $options = $this->defaultOptions($selection);

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $options = $this->submittedOptions($post);
            if ($options === null) {
                return $this->responses->text($kind, $kind->message('invalid_action'), 400);
            }

            if (!$this->responses->hasValidToken($kind->id('action'), $post['_token'] ?? null)) {
                $errorMessage = $this->responses->translate($kind, 'The form token is invalid. Reload the page and try again.');
            } else {
                $revisions = ListSelection::revisions($post['revisions'] ?? null, $ids);
                if ($revisions === null) {
                    return $this->responses->text($kind, $kind->message('invalid_revision_map'), 400);
                }
                try {
                    $skipped = $apply($actor->id, $revisions, $options);
                    if ($skipped === []) {
                        return $this->responses->redirect($kind->listRoute(), [], 303);
                    }
                    $status = 200;
                } catch (EditRejected $error) {
                    $errorMessage = $this->responses->translate($kind, $error->getMessage(), $error->parameters);
                } catch (EditConflict) {
                    $status = 409;
                    $errorMessage = $this->responses->translate($kind, $kind->message('selected_stale'));
                } catch (EditTargetNotFound) {
                    return $this->responses->text($kind, $kind->message('selected_not_found'), 404);
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $this->responses->translate($kind, 'Action outcome is uncertain. Reload before retrying.');
                }
            }
        }

        return $this->responses->page($request, 'identity_access/' . $kind->id('action') . '.html.twig', [
            'operation' => $operation,
            'options' => $options,
            'error_message' => $errorMessage,
            'skipped' => $skipped,
        ] + $selection, $status);
    }
}
