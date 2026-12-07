<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\SettingsAccess;
use Kadupul\Platform\Application\Port\SettingsCatalog;
use Kadupul\Platform\Application\Port\SettingsEditor;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsSaveResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Configuration > Settings. Realm 15 is checked before the worker starts; the
 * worker checks it again against the native session before it reads or writes.
 */
final readonly class SettingsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'settings';
    private const int FIELDS_MAX = 2000;
    private const int LIST_MAX = 2000;

    public function __construct(
        private ConsoleAccess $console,
        private SettingsAccess $access,
        private SettingsCatalog $catalog,
        private SettingsEditor $editor,
        private CsrfTokenManagerInterface $csrf,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {}

    #[Route('/settings', name: 'platform_settings', defaults: ['tab' => null], methods: ['GET', 'HEAD'])]
    #[Route('/settings/{tab}', name: 'platform_settings_tab', requirements: ['tab' => '[A-Za-z0-9_-]{1,64}'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ?string $tab): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (SettingsAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403);
        } catch (\Throwable) {
            return $this->unavailable();
        }
        $result = null;
        $submitted = [];
        if ($request->isMethod('POST') && $tab !== null) {
            if (!$this->tokenValid($request, 'platform_settings')) {
                return $this->text('The form has expired. Reload the page and try again.', 403);
            }
            $submitted = self::submitted($request);
            if ($submitted === null) {
                return $this->text('Invalid settings request.', 400);
            }
            try {
                $result = $this->editor->save($actor->id, $tab, $submitted);
            } catch (\Throwable) {
                return $this->text('Save outcome is uncertain. Reload before retrying.', 502);
            }
            if ($result->status === 'not_found') {
                return $this->text('Settings tab not found.', 404);
            }
        }
        try {
            $page = $this->catalog->page($actor->id, $tab);
        } catch (\Throwable) {
            return $this->text('Unable to load the settings. Reload before retrying.', 502);
        }
        if ($tab !== null && $page->tab !== $tab) {
            return $this->text('Settings tab not found.', 404);
        }

        return $this->render($request, $page, $result, $result?->status === 'invalid' ? $submitted : [], $result?->status === 'invalid' ? 422 : 200);
    }

    #[Route('/settings/mail/test-email', name: 'platform_settings_test_email', methods: ['POST'])]
    public function testEmail(Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (SettingsAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403);
        } catch (\Throwable) {
            return $this->unavailable();
        }
        if (!$this->tokenValid($request, 'platform_settings_test_email')) {
            return $this->text('The form has expired. Reload the page and try again.', 403);
        }
        try {
            $lines = $this->editor->sendTestEmail($actor->id);
        } catch (\Throwable) {
            return $this->text('Test email outcome is uncertain. Check the log before retrying.', 502);
        }

        try {
            $page = $this->catalog->page($actor->id, 'mail');
        } catch (\Throwable) {
            return $this->text('Unable to load the settings. Reload before retrying.', 502);
        }

        return $this->render($request, $page, null, [], 200, $lines);
    }

    /** A remote collector that cannot reach the main database has no settings to show. */
    private function unavailable(): Response
    {
        return $this->text('Settings are unavailable until this Data Collector can reach the main database.', 503);
    }

    private function tokenValid(Request $request, string $id): bool
    {
        $token = $request->request->all()['_token'] ?? null;

        return is_string($token) && $this->csrf->isTokenValid(new CsrfToken($id, $token));
    }

    /**
     * The submitted request values, read without InputBag::get(), which
     * throws on arrays. Every value must be text or a list of text.
     *
     * @return array<string, string|list<string>>|null
     */
    private static function submitted(Request $request): ?array
    {
        $fields = [];
        $values = $request->request->all();
        unset($values['_token']);
        if (count($values) > self::FIELDS_MAX) {
            return null;
        }
        foreach ($values as $name => $value) {
            if (!SettingsField::isName($name)) {
                return null;
            }
            if (is_array($value)) {
                if (!array_is_list($value) || count($value) > self::LIST_MAX || array_any($value, static fn(mixed $item): bool => !is_string($item) || preg_match('//u', $item) !== 1)) {
                    return null;
                }
                /** @var list<string> $value */
                $fields[$name] = $value;
            } elseif (is_string($value) && preg_match('//u', $value) === 1) {
                $fields[$name] = $value;
            } else {
                return null;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, string|list<string>> $submitted
     * @param list<string>|null $report the test email report, shown on the Mail tab
     */
    private function render(Request $request, SettingsPage $page, ?SettingsSaveResult $result, array $submitted, int $status, ?array $report = null): Response
    {
        $plugin = [];
        foreach (array_keys($page->tabs) as $key) {
            $plugin[$key] = $page->isPluginTab($key);
        }
        // Redisplay what was submitted after a refused save, except secrets, which are never echoed.
        $values = [];
        foreach ($page->fields as $field) {
            if (!$field->secret && array_key_exists($field->name, $submitted)) {
                $values[$field->name] = $submitted[$field->name];
            }
            foreach ($field->items as $item) {
                if ($result !== null) {
                    $values[$item['name']] = array_key_exists($item['name'], $submitted) ? 'on' : '';
                }
            }
            if ($result !== null && $field->method === 'checkbox' && !$field->locked) {
                $values[$field->name] = array_key_exists($field->name, $submitted) ? 'on' : '';
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render('platform/settings.html.twig', [
            'page' => $page,
            'plugin_tabs' => $plugin,
            'values' => $result?->status === 'invalid' ? $values : [],
            'result' => $result,
            'report' => $report,
        ]), $status, self::HEADERS);
    }

    private function text(string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
