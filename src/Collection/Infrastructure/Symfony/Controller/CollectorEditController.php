<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony\Controller;

use Kadupul\Collection\Application\Command\SaveCollector;
use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Port\CollectorAddressResolver;
use Kadupul\Collection\Application\Port\CollectorConnectionTester;
use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Application\Query\CollectorRefused;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorRecord;
use Kadupul\Collection\Infrastructure\Symfony\Form\CollectorType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The pollers.php editor: save, the remote database connection test, and the
 * time zone lookup its form used. The test posts the same form and never saves.
 */
final readonly class CollectorEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'collector';

    #[Route('/data-collection/collectors/{id}/edit', name: 'collection_collector_edit', requirements: ['id' => '[1-9][0-9]{0,4}'], methods: ['GET', 'HEAD', 'POST'])]
    public function edit(int $id, Request $request, ConsoleAccess $console, CollectorAccess $access, CollectorEditor $editor, CollectorAddressResolver $resolver, LegacyConfiguration $configuration, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'collector'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (CollectorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        if ($request->isMethod('POST') && ($refused = self::refuseOffPrimary($configuration, $translator)) !== null) {
            return $refused;
        }
        [$collector, $denied] = $this->load($id, $editor, $translator);
        if ($denied !== null) {
            return $denied;
        }
        $form = $this->form($collector, $forms, $urls);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted() && $this->valid($form, $translator)) {
            try {
                $warnings = (new SaveCollector($editor, $resolver))($actor->id, $id, self::change($form, $collector), self::field(self::data($form), 'revision'));
                // Legacy returned to the collector after saving.
                return new RedirectResponse($urls->generate('collection_collector_edit', ['id' => $id, 'saved' => 1] + ($warnings === [] ? [] : ['insecure' => 1])), 303, self::HEADERS);
            } catch (CollectorAccessDenied $error) {
                return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
            } catch (CollectorRefused $error) {
                foreach ($error->reasons as [$message, $parameters]) {
                    $form->addError(new FormError($translator->trans($message, $parameters, self::DOMAIN)));
                }
            } catch (\InvalidArgumentException $error) {
                $form->addError(new FormError($translator->trans($error->getMessage(), [], self::DOMAIN)));
                $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'not found') ? 404 : 422);
            } catch (\Throwable) {
                $status = 502;
                $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
            }
        }
        return $this->render($request, $twig, $editor, $collector, $form, $status, null);
    }

    /** The Test Connection button: the submitted remote database settings, with the stored password only when they match the stored ones. */
    #[Route('/data-collection/collectors/{id}/connection-test', name: 'collection_collector_connection_test', requirements: ['id' => '[1-9][0-9]{0,4}'], methods: ['POST'])]
    public function test(int $id, Request $request, ConsoleAccess $console, CollectorAccess $access, CollectorEditor $editor, CollectorConnectionTester $tester, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'collector'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (CollectorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        [$collector, $denied] = $this->load($id, $editor, $translator);
        if ($denied !== null) {
            return $denied;
        }
        if ($collector->isPrimary()) {
            return self::message('The Main Data Collector has no remote database to test.', 400, $translator);
        }
        $form = $this->form($collector, $forms, $urls);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$this->valid($form, $translator)) {
            return $this->render($request, $twig, $editor, $collector, $form, 422, null);
        }
        $data = self::data($form);
        $settings = [
            'dbhost' => self::field($data, 'dbhost'), 'dbuser' => self::field($data, 'dbuser'), 'dbdefault' => self::field($data, 'dbdefault'),
            'dbport' => (int) self::field($data, 'dbport'), 'dbretries' => (int) self::field($data, 'dbretries'), 'dbssl' => ($data['dbssl'] ?? false) === true,
            'dbsslkey' => self::field($data, 'dbsslkey'), 'dbsslcert' => self::field($data, 'dbsslcert'), 'dbsslca' => self::field($data, 'dbsslca'),
        ];
        $password = self::field($data, 'dbpass');
        $stored = $password === '' && ($data['dbpass_clear'] ?? false) !== true;
        // The stored password is only sent to the server and account it was saved for.
        if ($stored && !self::sameConnection($collector, $settings)) {
            $form->get('dbpass')->addError(new FormError($translator->trans('Enter the remote database password to test changed connection settings.', [], self::DOMAIN)));
            return $this->render($request, $twig, $editor, $collector, $form, 422, null);
        }
        try {
            if ($stored) {
                $password = $editor->storedPassword($id) ?? '';
            }
            $connected = $tester->connects($settings, $password);
        } catch (\Throwable) {
            $connected = false;
        }
        return $this->render($request, $twig, $editor, $collector, $form, 200, $connected);
    }

    /** The old ajax_tz autocomplete: [{label, value}] for names containing the term. */
    #[Route('/data-collection/collectors/timezones', name: 'collection_collector_timezones', methods: ['GET', 'HEAD'])]
    public function timezones(Request $request, ConsoleAccess $console, CollectorAccess $access, CollectorEditor $editor, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'collector'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (CollectorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        $term = $request->query->all()['term'] ?? '';
        if (!is_string($term) || mb_strlen($term) > 40) {
            return self::message('Invalid list filters.', 400, $translator);
        }
        try {
            $names = $editor->timezones($term);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        return new JsonResponse(array_map(static fn(string $name): array => ['label' => $name, 'value' => $name], $names), 200, self::HEADERS);
    }

    /** @return array{CollectorRecord, null}|array{null, Response} */
    private function load(int $id, CollectorEditor $editor, TranslatorInterface $translator): array
    {
        try {
            $collector = $editor->find($id);
        } catch (\Throwable) {
            return [null, self::message('Unable to load the Data Collector. Reload before retrying.', 502, $translator)];
        }
        if ($collector === null) {
            return [null, self::message('Data Collector not found.', 404, $translator)];
        }
        return [$collector, null];
    }

    /** @return FormInterface<array<string, mixed>> */
    private function form(CollectorRecord $collector, FormFactoryInterface $forms, UrlGeneratorInterface $urls): FormInterface
    {
        $initial = $collector->settings + ['revision' => $collector->revision];
        // pollers.php showed the PHP default zone when none was stored.
        if (($initial['timezone'] ?? '') === '') {
            $initial['timezone'] = ini_get('date.timezone');
        }
        foreach (['processes', 'threads', 'dbport', 'dbretries'] as $field) {
            if (isset($initial[$field])) {
                $initial[$field] = (string) $initial[$field];
            }
        }
        if (isset($initial['dbssl'])) {
            $initial['dbssl'] = $initial['dbssl'] === 'on';
        }
        return $forms->create(CollectorType::class, $initial, [
            'remote' => !$collector->isPrimary(),
            'action' => $urls->generate('collection_collector_edit', ['id' => $collector->id]),
        ]);
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private function valid(FormInterface $form, TranslatorInterface $translator): bool
    {
        if ($form->getExtraData() !== []) {
            $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
        }
        return $form->isValid();
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private static function change(FormInterface $form, CollectorRecord $collector): CollectorChange
    {
        $data = self::data($form);
        $settings = [];
        foreach (['name', 'hostname', 'timezone', 'notes'] as $field) {
            $settings[$field] = self::field($data, $field);
        }
        $settings['processes'] = (int) self::field($data, 'processes');
        $settings['threads'] = (int) self::field($data, 'threads');
        if ($collector->isPrimary()) {
            return new CollectorChange($settings, null);
        }
        $settings['sync_interval'] = is_int($data['sync_interval'] ?? null) ? $data['sync_interval'] : 0;
        foreach (['dbdefault', 'dbhost', 'dbuser', 'dbsslkey', 'dbsslcert', 'dbsslca'] as $field) {
            $settings[$field] = self::field($data, $field);
        }
        $settings['dbport'] = (int) self::field($data, 'dbport');
        $settings['dbretries'] = (int) self::field($data, 'dbretries');
        $settings['dbssl'] = ($data['dbssl'] ?? false) === true ? 'on' : '';
        $password = self::field($data, 'dbpass');
        // A typed password wins over the clear box; a blank one keeps the stored password unless cleared.
        return new CollectorChange($settings, $password !== '' ? $password : (($data['dbpass_clear'] ?? false) === true ? '' : null));
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private function render(Request $request, Environment $twig, CollectorEditor $editor, CollectorRecord $collector, FormInterface $form, int $status, ?bool $connected): Response
    {
        if ($request->isMethod('HEAD')) {
            return new Response('', $status, self::HEADERS);
        }
        try {
            $timezones = $editor->timezones('', 1000);
        } catch (\Throwable) {
            $timezones = [];
        }
        $query = $request->query->all();
        return new Response($twig->render('collection/collector_edit.html.twig', [
            'collector' => $collector,
            'form' => $form->createView(),
            'timezones' => $timezones,
            'connected' => $connected,
            // Read without InputBag::get(), which throws on arrays.
            'saved' => ($query['saved'] ?? null) === '1',
            'insecure' => ($query['insecure'] ?? null) === '1',
        ]), $status, self::HEADERS);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     * @return array<string, mixed>
     */
    private static function data(FormInterface $form): array
    {
        return $form->getData();
    }

    /** @param array{dbhost: string, dbuser: string, dbdefault: string, dbport: int, dbretries: int, dbssl: bool, dbsslkey: string, dbsslcert: string, dbsslca: string} $settings */
    private static function sameConnection(CollectorRecord $collector, array $settings): bool
    {
        $stored = $collector->settings;
        foreach (['dbhost', 'dbuser', 'dbdefault', 'dbsslkey', 'dbsslcert', 'dbsslca'] as $field) {
            if ((string) ($stored[$field] ?? '') !== $settings[$field]) {
                return false;
            }
        }
        return (int) ($stored['dbport'] ?? 0) === $settings['dbport'] && (($stored['dbssl'] ?? '') === 'on') === $settings['dbssl'];
    }

    /** @param array<string, mixed> $data */
    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /** The poller table is replicated from the primary, and the audited write runs only there. */
    private static function refuseOffPrimary(LegacyConfiguration $configuration, TranslatorInterface $translator): ?Response
    {
        return ($configuration->values()['collector_id'] ?? null) === 1 ? null : self::message('Data Collectors can only be changed on the Main Data Collector.', 409, $translator);
    }

    private static function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
