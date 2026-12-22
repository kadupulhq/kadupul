<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateItemEditorGateway;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateItemEditorState;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphTemplateItemEditType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphTemplateItemEditController
{
    private const string DOMAIN = 'graph_template';
    private const string UNAVAILABLE = 'Unable to load the Graph Template. Reload before retrying.';
    private const string NOT_FOUND = 'Graph Template item not found.';
    private const string TEMPLATE_NOT_FOUND = 'Graph Template not found.';
    private const string STALE = 'The items of the Graph Template changed since you opened this page. Reload before retrying.';

    #[Route('/templates/graphs/{id}/items/new', name: 'graph_template_item_create', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/graphs/{id}/items/{item}/edit', name: 'graph_template_item_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_10')]
    public function __invoke(int $id, Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateItemEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, int $item = 0): Response
    {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphTemplateSelection::ID_MAX) {
            return $page->text(self::TEMPLATE_NOT_FOUND, 404);
        }
        if ($item > GraphTemplateEdit::ROW_ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }

        $query = $request->query->all();
        $filter = null;
        if (array_key_exists('data_template_id', $query)) {
            try {
                $parsed = LegacyRequestId::parse($query['data_template_id'], 'Invalid Graph Template item request.', 10);
                if ($parsed > GraphTemplateSelection::ID_MAX) {
                    throw new \InvalidArgumentException();
                }
                $filter = $parsed;
            } catch (\InvalidArgumentException) {
                return $page->text('Invalid Graph Template item request.', 400);
            }
        }
        // When posting with a changed data_template_id filter, ensure all data sources remain offered so Symfony ChoiceType accepts task_item_id.
        if ($request->isMethod('POST')) {
            $filter = 0;
        }

        $state = $page->read(
            fn(): GraphTemplateItemEditorState => GraphTemplateItemEditorState::fromArray($gateway->findItem($actor->id, $id, $item, $filter)),
            missing: self::NOT_FOUND,
            also: self::TEMPLATE_NOT_FOUND,
        );
        if ($state instanceof Response) {
            return $state;
        }

        $actionUrl = $item === 0
            ? $urls->generate('graph_template_item_create', ['id' => $id])
            : $urls->generate('graph_template_item_edit', ['id' => $id, 'item' => $item]);
        $form = $forms->create(GraphTemplateItemEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $actionUrl,
        ]);
        $status = $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $item, $state, $urls): Response|int {
            $data = $form->getData();
            $revision = $data['revision'] ?? null;
            if (!ConsolePage::isRevision($revision)) {
                $form->addError($page->error('Invalid Graph Template item request.'));

                return 422;
            }
            $gateway->saveItem($actor->id, $id, $item, $state->edit($data), $revision);

            return $page->redirect($urls->generate('graph_template_edit', ['id' => $id, 'item' => 'saved']));
        }, self::NOT_FOUND, self::STALE, also: self::TEMPLATE_NOT_FOUND, target: TemplateEditorForm::named(...));
        if ($status instanceof Response) {
            return $status;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/graph_template_item_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
        ]), $status);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
