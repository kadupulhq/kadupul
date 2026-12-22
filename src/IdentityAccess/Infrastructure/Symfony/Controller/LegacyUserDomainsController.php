<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the user_domains.php shim.
 */
final readonly class LegacyUserDomainsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_domain';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array SORT_ALIASES = ['domain_name' => 'name', 'type' => 'domain_type', 'defdomain' => 'default_domain', 'user_id' => 'effective_user'];

    #[Route('/administration/domains/legacy', name: 'user_domain_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(Request $request, ConsoleAccess $console, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This User Domain form has expired. Open User Domains again and use the editor.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid User Domain link.', 400, $translator);
        }

        try {
            return match ($action) {
                '', 'list' => new RedirectResponse(
                    $urls->generate('admin_user_domains', LegacyListLinks::listQuery(ListScreen::UserDomains, $query, self::LIST_KEYS, self::SORT_ALIASES)),
                    302,
                    self::HEADERS,
                ),
                'edit' => $this->editor($urls, $query),
                default => $this->text('Open User Domains and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid User Domain link.', 400, $translator);
        }
    }

    /** @param array<mixed> $query */
    private function editor(UrlGeneratorInterface $urls, array $query): Response
    {
        $rawId = $query['domain_id'] ?? ($query['id'] ?? '');
        $id = LegacyListLinks::id($rawId, UserDomainEdit::ID_MAX);
        if ($id === 0) {
            return new RedirectResponse($urls->generate('user_domain_create'), 302, self::HEADERS);
        }

        return new RedirectResponse($urls->generate('user_domain_edit', ['id' => $id]), 302, self::HEADERS);
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
