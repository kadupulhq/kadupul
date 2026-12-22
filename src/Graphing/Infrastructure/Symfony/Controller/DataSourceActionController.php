<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Infrastructure\Symfony\BulkSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class DataSourceActionController
{
    private const string DOMAIN = 'data_source';
    private const string UNAVAILABLE = 'Unable to load Data Sources. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Data Sources no longer exist.';
    private const string INVALID = 'Invalid Data Source selection.';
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
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        $ids = $page->selection($request, BulkSelection::ids($request, 'data_source_action', DataSourceEdit::ID_MAX), DataSourceEdit::MAX_BATCH, self::INVALID, $urls->generate('data_source_list'));
        if ($ids instanceof Response) {
            return $ids;
        }

        $selection = $page->read(fn(): array => $gateway->select($actor->id, $operation, $ids), missing: self::NOT_FOUND, rejected: $request->isMethod('POST') ? 422 : 400);
        if ($selection instanceof Response) {
            return $selection;
        }

        [$items, $revisions] = BulkSelection::rows($selection['items'] ?? null, 'name');
        $devices = BulkSelection::choicesById($selection['devices'] ?? []);
        $dependentGraphs = BulkSelection::names($selection['dependent_graphs'] ?? []);
        $deleteModes = BulkSelection::choicesById($selection['delete_modes'] ?? []);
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
        $status = $page->bulk($request, $form, $ids, self::INVALID, function (array $revisions) use ($page, $form, $gateway, $actor, $operation, $urls): Response {
            $data = $form->getData();
            $options = [
                'delete_type' => is_int($data['delete_type'] ?? null) ? $data['delete_type'] : 1,
                'host_id' => is_int($data['host_id'] ?? null) ? $data['host_id'] : 0,
            ];
            $gateway->apply($actor->id, $operation, $revisions, $options);

            return $page->redirect($urls->generate('data_source_list'));
        }, self::NOT_FOUND, self::STALE);
        if ($status instanceof Response) {
            return $status;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/data_source_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'dependentGraphs' => $dependentGraphs,
            'form' => $form->createView(),
        ]), $status);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
