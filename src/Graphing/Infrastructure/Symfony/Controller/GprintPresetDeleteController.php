<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GprintPresetAccess;
use Kadupul\Graphing\Application\Port\GprintPresetStore;
use Kadupul\Graphing\Application\Query\GprintPresetAccessDenied;
use Kadupul\Graphing\Domain\GprintPresetFilters;
use Kadupul\Graphing\Infrastructure\Symfony\FilteredDeleteAction;
use Kadupul\Graphing\Infrastructure\Symfony\FilteredDeleteActionSpec;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GprintPresetDeletionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class GprintPresetDeleteController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string INVALID = 'Invalid GPRINT preset selection.';
    private const string UNAVAILABLE = 'Unable to prepare GPRINT Preset deletion.';

    #[Route('/graphing/gprint-presets/actions/delete', name: 'gprint_preset_delete', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, GprintPresetAccess $access, GprintPresetStore $store, FilteredDeleteAction $action, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'gprint'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (GprintPresetAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'gprint'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans(self::INVALID, [], 'gprint'), 400, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'gprint'), 502, self::HEADERS);
        }
        return $action->handle($request, $actor->id, new FilteredDeleteActionSpec(
            domain: 'gprint',
            route: 'gprint_preset_delete',
            listRoute: 'gprint_preset_list',
            formType: GprintPresetDeletionType::class,
            template: 'graphing/gprint_preset_delete.html.twig',
            maxSelection: GprintPresetStore::MAX_DELETE_SELECTION,
            denial: static fn(\Throwable $error): ?int => $error instanceof GprintPresetAccessDenied ? ($error->unauthenticated ? 401 : 403) : null,
            filters: static fn(array $query): array => GprintPresetFilters::fromQuery($query, $store->defaultRows(), $store->defaultHasGraphs())->query(),
            find: $store->findMany(...),
            delete: static fn(int $actor, array $ids, array $revisions) => $store->delete($actor, $ids, $revisions),
            invalid: self::INVALID,
            unavailable: self::UNAVAILABLE,
            missing: 'One or more selected GPRINT Presets no longer exist.',
            unexpected: 'Unexpected fields were submitted.',
            changed: 'The selected GPRINT Presets changed. Reload before continuing.',
            inUse: 'GPRINT Presets in use by a graph or graph template cannot be deleted.',
            uncertain: 'Delete outcome is uncertain. Check the GPRINT Preset list before retrying.',
        ));
    }
}
