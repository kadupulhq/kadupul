<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class DataSourceActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_source';
    private const string UNAVAILABLE = 'Unable to load Data Sources. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Data Sources no longer exist.';
    private const string STALE = 'One or more selected Data Sources changed since you opened this page. Reload before retrying.';

    #[Route(
        '/graphing/data-sources/actions/{operation}',
        name: 'data_source_action',
        requirements: ['operation' => 'delete|change-device|enable|disable|reapply-names'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_3')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $actor = $access->authorize();
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $ids = $request->isMethod('POST')
            ? self::parseSelectionIds($request->request->all()['data_source_action']['selection'] ?? null, DataSourceEdit::ID_MAX)
            : self::parseSelectionIds($request->query->all()['id'] ?? null, DataSourceEdit::ID_MAX);

        if ($ids === null || count($ids) > DataSourceEdit::MAX_BATCH) {
            return $this->text(
                $ids !== null && count($ids) > DataSourceEdit::MAX_BATCH ? 'Select up to %count% rows at a time.' : 'Invalid Data Source selection.',
                $request->isMethod('POST') ? 422 : 400,
                $translator,
                $ids !== null && count($ids) > DataSourceEdit::MAX_BATCH ? ['%count%' => DataSourceEdit::MAX_BATCH] : [],
            );
        }
        if ($ids === []) {
            return $request->isMethod('POST')
                ? $this->text('Invalid Data Source selection.', 422, $translator)
                : new RedirectResponse($urls->generate('data_source_list'), 303, self::HEADERS);
        }

        try {
            $selection = $gateway->select($actor->id, $operation, $ids);
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataSourceRejected $error) {
            return $this->text($error->getMessage(), $request->isMethod('POST') ? 422 : 400, $translator, $error->parameters);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $items = [];
        $revisions = [];
        if (is_array($selection['items'] ?? null)) {
            foreach ($selection['items'] as $item) {
                if (is_array($item) && is_int($item['id'] ?? null) && is_string($item['revision'] ?? null)) {
                    $items[] = [
                        'id' => $item['id'],
                        'name' => is_scalar($item['name'] ?? null) ? (string) $item['name'] : '',
                    ];
                    $revisions[$item['id']] = $item['revision'];
                }
            }
        }
        $devices = self::intStringMap($selection['devices'] ?? []);
        $dependentGraphs = [];
        if (is_array($selection['dependent_graphs'] ?? null)) {
            foreach ($selection['dependent_graphs'] as $title) {
                if (is_scalar($title)) {
                    $dependentGraphs[] = (string) $title;
                }
            }
        }
        $deleteModes = self::intStringMap($selection['delete_modes'] ?? []);
        $defaultDeleteMode = is_int($selection['default_delete_mode'] ?? null) ? $selection['default_delete_mode'] : 1;

        $defaults = [
            'selection' => implode(',', array_keys($revisions)),
            'revisions' => json_encode($revisions, JSON_THROW_ON_ERROR),
            'delete_type' => $defaultDeleteMode,
            'host_id' => 0,
        ];

        $form = $forms->create(DataSourceActionType::class, $defaults, [
            'operation' => $operation,
            'devices' => $devices,
            'delete_modes' => $deleteModes,
            'action' => $urls->generate('data_source_action', ['operation' => $operation]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            $submittedRevisions = self::parseRevisions($form->get('revisions')->getData(), $ids);
            if ($submittedRevisions === null) {
                $form->addError(new FormError($translator->trans('Invalid Data Source selection.', [], self::DOMAIN)));
            }
            if ($form->isValid() && $submittedRevisions !== null) {
                $data = $form->getData();
                $options = [
                    'delete_type' => is_int($data['delete_type'] ?? null) ? $data['delete_type'] : 1,
                    'host_id' => is_int($data['host_id'] ?? null) ? $data['host_id'] : 0,
                ];
                try {
                    $gateway->apply($actor->id, $operation, $submittedRevisions, $options);

                    return new RedirectResponse($urls->generate('data_source_list'), 303, self::HEADERS);
                } catch (DataSourceAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (DataSourceRejected $error) {
                    TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (DataSourceConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (DataSourceNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Action outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_source_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'dependentGraphs' => $dependentGraphs,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    /**
     * @return list<int>|null
     */
    private static function parseSelectionIds(mixed $raw, int $max): ?array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $parts = is_string($raw) ? explode(',', $raw) : (is_array($raw) && array_is_list($raw) ? $raw : null);
        if ($parts === null) {
            return null;
        }
        $ids = [];
        foreach ($parts as $part) {
            if (is_int($part)) {
                $part = (string) $part;
            }
            if (!is_string($part) || preg_match('/\A[1-9][0-9]{0,9}\z/', $part) !== 1 || (int) $part > $max) {
                return null;
            }
            $ids[(int) $part] = (int) $part;
        }

        return array_values($ids);
    }

    /**
     * @param list<int> $expectedIds
     * @return array<int, string>|null
     */
    private static function parseRevisions(mixed $raw, array $expectedIds): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || count($decoded) !== count($expectedIds)) {
            return null;
        }
        $revisions = [];
        foreach ($expectedIds as $id) {
            $rev = $decoded[$id] ?? $decoded[(string) $id] ?? null;
            if (!is_string($rev) || preg_match('/\A[a-f0-9]{64}\z/D', $rev) !== 1) {
                return null;
            }
            $revisions[$id] = $rev;
        }

        return $revisions;
    }

    /** @return array<int, string> */
    private static function intStringMap(mixed $raw): array
    {
        $map = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                if ((is_int($k) || preg_match('/\A-?[0-9]+\z/', $k) === 1) && is_scalar($v)) {
                    $map[(int) $k] = (string) $v;
                }
            }
        }

        return $map;
    }

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /** @param array<string, string|int> $params */
    private function text(string $message, int $status, TranslatorInterface $translator, array $params = []): Response
    {
        return new Response($translator->trans($message, $params, self::DOMAIN), $status, self::HEADERS);
    }
}
