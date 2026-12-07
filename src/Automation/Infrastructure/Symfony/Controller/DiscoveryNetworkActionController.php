<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveryLauncher;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\DiscoveryNetwork;
use Kadupul\Automation\Infrastructure\Symfony\AutomationBulkAction;
use Kadupul\Automation\Infrastructure\Symfony\AutomationBulkActionSpec;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Confirms, then applies, the Network list's Delete, Disable, Enable, Discover Now and Cancel Discovery actions. */
final readonly class DiscoveryNetworkActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string UNAVAILABLE = 'Unable to load Networks. Reload before retrying.';

    #[Route('/automation/networks/actions/{operation}', name: 'automation_network_action', requirements: ['operation' => 'delete|enable|disable|discover|cancel'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, TranslatorInterface $translator, AutomationBulkAction $action, DiscoveryNetworkStore $store, DiscoveryLauncher $launcher, Environment $twig): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        return $action->handle($request, $actor->id, new AutomationBulkActionSpec(
            domain: 'automation',
            route: 'automation_network_action',
            routeParameters: ['operation' => $operation],
            returnRoute: 'admin_networks',
            formOptions: ['csrf_token_id' => 'automation_network_action', 'debug' => $operation === 'discover'],
            formData: [],
            template: 'automation/automation_bulk_action.html.twig',
            templateParameters: ['operation' => $operation, 'noun' => 'networks', 'cancel_route' => 'admin_networks'],
            maxSelection: DiscoveryNetworkStore::MAX_SELECTION,
            maxId: 4294967295,
            find: static fn(array $ids): array => array_map(
                static fn(DiscoveryNetwork $network): array => ['name' => $network->name, 'revision' => $network->revision],
                $store->findNetworks($ids),
            ),
            apply: static function (int $actor, array $ids, array $revisions, array $data) use ($operation, $store, $launcher, $twig, $request): ?Response {
                match ($operation) {
                    'delete' => $store->deleteNetworks($actor, $ids, $revisions),
                    'enable', 'disable' => $store->setEnabled($actor, $ids, $revisions, $operation === 'enable'),
                    'cancel' => $store->cancelDiscovery($actor, $ids, $revisions),
                    default => null,
                };
                if ($operation !== 'discover') {
                    return null;
                }
                // Starting a discovery writes nothing, so a changed network is only refused when it is missing or renamed.
                $current = $store->findNetworks($ids);
                foreach ($ids as $id) {
                    if (!isset($current[$id]) || $current[$id]->revision !== $revisions[$id]) {
                        throw new \InvalidArgumentException('The discovery network changed since you opened this form. Reload before saving.');
                    }
                }
                $outcomes = $launcher->discover($actor, $ids, ($data['debug'] ?? false) === true);
                return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/discovery_network_discover.html.twig', [
                    'outcomes' => array_map(static fn(int $id): array => ['name' => $current[$id]->name, 'outcome' => $outcomes[$id]], $ids),
                ]), 200, ['Cache-Control' => 'private, no-store']);
            },
            empty: 'Select at least one Network.',
            tooMany: 'Select at most 100 Networks at a time.',
            invalid: 'Invalid Network selection.',
            missing: 'One or more selected Networks no longer exist.',
            unavailable: self::UNAVAILABLE,
            uncertain: match ($operation) {
                'delete' => 'Delete outcome is uncertain. Check the Network list before retrying.',
                'enable' => 'Enable outcome is uncertain. Check the Network list before retrying.',
                'disable' => 'Disable outcome is uncertain. Check the Network list before retrying.',
                'discover' => 'Discovery start outcome is uncertain. Check the Network list before retrying.',
                default => 'Cancel outcome is uncertain. Check the Network list before retrying.',
            },
        ));
    }
}
