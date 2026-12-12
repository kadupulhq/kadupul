<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Domain\DiscoveryNetwork;
use Kadupul\Automation\Domain\DiscoveryNetworkChange;
use Kadupul\Automation\Infrastructure\Symfony\Form\DiscoveryNetworkType;
use Kadupul\Automation\Infrastructure\Symfony\AutomationEditSubmission;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The automation_networks.php edit form; the list, its bulk actions and discovery runs remain legacy. */
final class DiscoveryNetworkEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'discovery_network';

    #[Route('/automation/networks/new', name: 'automation_network_create', methods: ['GET', 'HEAD', 'POST'])]
    public function create(Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, DiscoveryNetworkStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $loaded = AutomationEditSubmission::load($console, $access, self::messages($translator), static fn(): array => [$store->defaults(), $store->choices()]);
        if ($loaded instanceof Response) {
            return $loaded;
        }
        [$actorId, [$defaults, $choices]] = $loaded;
        return $this->edit($actorId, null, $defaults, $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    #[Route('/automation/networks/{id}/edit', name: 'automation_network_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function update(int $id, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, DiscoveryNetworkStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $loaded = AutomationEditSubmission::load($console, $access, self::messages($translator), static function () use ($store, $id): array {
            $network = $store->find($id);

            return [$network, $network === null ? null : $store->choices()];
        });
        if ($loaded instanceof Response) {
            return $loaded;
        }
        [$actorId, [$network, $choices]] = $loaded;
        if ($network === null) {
            return new Response($translator->trans('Discovery network not found.', [], self::DOMAIN), 404, self::HEADERS);
        }
        return $this->edit($actorId, $network, $network->settings, $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    /**
     * @param array<string, bool|int|string|list<int>> $settings
     * @param array{pollers: array<int, string>, sites: array<int, string>, snmp: array<int, string>} $choices
     */
    private function edit(int $actorId, ?DiscoveryNetwork $network, array $settings, array $choices, Request $request, DiscoveryNetworkStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $form = $forms->create(DiscoveryNetworkType::class, $settings + ['revision' => $network->revision ?? ''], $choices + [
            'action' => $network === null ? $urls->generate('automation_network_create') : $urls->generate('automation_network_edit', ['id' => $network->id]),
            'csrf_token_id' => $network === null ? 'automation_network_create' : 'automation_network_edit',
        ]);
        $outcome = AutomationEditSubmission::handle($request, $form, static fn(string $message, array $parameters): string => $translator->trans($message, $parameters, self::DOMAIN), self::messages($translator), function (array $data) use ($actorId, $network, $store, $urls): Response {
            $change = new DiscoveryNetworkChange(array_diff_key($data, ['revision' => true]));
            $saved = $store->save($actorId, $network?->id, $change, $network === null ? null : (is_string($data['revision'] ?? null) ? $data['revision'] : ''));
            // Legacy returned to the network after saving.
            return new RedirectResponse($urls->generate('automation_network_edit', ['id' => $saved, 'saved' => 1]), 303, self::HEADERS);
        });
        if ($outcome instanceof Response) {
            return $outcome;
        }
        return AutomationEditSubmission::page($request, $twig, 'automation/discovery_network_edit.html.twig', ['network' => $network], $form, $outcome);
    }

    /** @return array{unexpected: string, denied: string, uncertain: string, unavailable: string} this page's fixed messages, in its own domain */
    private static function messages(TranslatorInterface $translator): array
    {
        return [
            'unexpected' => $translator->trans('Unexpected fields were submitted.', [], self::DOMAIN),
            'denied' => $translator->trans('Access denied.', [], self::DOMAIN),
            'uncertain' => $translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN),
            'unavailable' => $translator->trans('Unable to load the discovery network. Reload before retrying.', [], self::DOMAIN),
        ];
    }
}
