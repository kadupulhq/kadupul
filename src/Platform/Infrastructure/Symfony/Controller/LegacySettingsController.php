<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\SettingsAccess;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * settings.php links and bookmarks. Reading opens the Symfony page; the old
 * form posts and the GET test email no longer change anything.
 */
final readonly class LegacySettingsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private ConsoleAccess $console,
        private SettingsAccess $access,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    #[Route('/legacy/settings', name: 'platform_settings_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401);
        }
        try {
            $this->access->authorize();
        } catch (SettingsAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403);
        } catch (\Throwable) {
            return $this->text('Settings are unavailable until this Data Collector can reach the main database.', 503);
        }
        if ($request->isMethod('POST')) {
            return $this->text('The form has expired. Reload the page and try again.', 409);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if ($action === 'send_test') {
            return $this->text('Use the Mail tab to send a test email.', 405, ['Allow' => 'GET, HEAD']);
        }
        if ($action !== '') {
            return $this->text('Invalid settings request.', 400);
        }
        $tab = $query['tab'] ?? null;
        if ($tab === null) {
            return new RedirectResponse($this->urls->generate('platform_settings'), 302, self::HEADERS);
        }
        if (!SettingsPage::isTab($tab)) {
            return $this->text('Invalid settings request.', 400);
        }

        return new RedirectResponse($this->urls->generate('platform_settings_tab', ['tab' => $tab]), 302, self::HEADERS);
    }

    /** @param array<string, string> $headers */
    private function text(string $message, int $status, array $headers = []): Response
    {
        return new Response($this->translator->trans($message, [], 'settings'), $status, self::HEADERS + $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
