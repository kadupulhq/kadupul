<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Command\DeletePaletteColors;
use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Application\Port\PaletteColorStore;
use Kadupul\Graphing\Application\Query\FindPaletteColors;
use Kadupul\Graphing\Application\Query\PaletteColorAccessDenied;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Infrastructure\Symfony\FilteredDeleteAction;
use Kadupul\Graphing\Infrastructure\Symfony\FilteredDeleteActionSpec;
use Kadupul\Graphing\Infrastructure\Symfony\Form\PaletteColorDeletionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PaletteColorDeleteController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string INVALID = 'Invalid color selection.';
    private const string UNAVAILABLE = 'Unable to prepare Color deletion.';

    #[Route('/graphing/colors/actions/delete', name: 'palette_color_delete', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, PaletteColorAccess $access, PaletteColorStore $store, FindPaletteColors $find, DeletePaletteColors $delete, FilteredDeleteAction $action, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'palette'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (PaletteColorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'palette'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans(self::INVALID, [], 'palette'), 400, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'palette'), 502, self::HEADERS);
        }
        return $action->handle($request, $actor->id, new FilteredDeleteActionSpec(
            domain: 'palette',
            route: 'palette_color_delete',
            listRoute: 'palette_color_list',
            formType: PaletteColorDeletionType::class,
            template: 'graphing/palette_color_delete.html.twig',
            maxSelection: PaletteColorStore::MAX_DELETE_SELECTION,
            denial: static fn(\Throwable $error): ?int => $error instanceof PaletteColorAccessDenied ? ($error->unauthenticated ? 401 : 403) : null,
            filters: static fn(array $query): array => PaletteColorFilters::fromQuery($query, $store->defaultRows(), $store->defaultHasGraphs())->query(),
            find: $find(...),
            delete: static fn(int $actor, array $ids, array $revisions) => $delete($ids, $revisions),
            invalid: self::INVALID,
            unavailable: self::UNAVAILABLE,
            missing: 'One or more selected Colors no longer exist.',
            unexpected: 'Unexpected fields were submitted.',
            changed: 'The selected Colors changed. Reload before continuing.',
            inUse: 'Colors in use by a graph or graph template cannot be deleted.',
            uncertain: 'Delete outcome is uncertain. Check the Color list before retrying.',
        ));
    }
}
