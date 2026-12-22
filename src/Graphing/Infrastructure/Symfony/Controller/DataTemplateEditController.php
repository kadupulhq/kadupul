<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateEditorState;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateEditType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateRrdActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class DataTemplateEditController
{
    private const string DOMAIN = 'data_template';
    private const string UNAVAILABLE = 'Unable to load the Data Template. Reload before retrying.';
    private const string NOT_FOUND = 'Data Template not found.';
    private const string ITEM_NOT_FOUND = 'Data Template item not found.';
    private const string STALE = 'The Data Template changed since you opened this page. Reload before retrying.';

    #[Route('/templates/data-sources/new', name: 'data_template_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/data-sources/{id}/edit', name: 'data_template_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function __invoke(Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, int $id = 0): Response
    {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), fn(): int => $access->authorize()->id);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $query = $request->query->all();
        $viewRrd = 0;
        if (array_key_exists('view_rrd', $query)) {
            try {
                $viewRrd = LegacyRequestId::parse($query['view_rrd'], 'Invalid Data Template request.', 10);
                if ($viewRrd > DataTemplateEdit::ROW_ID_MAX) {
                    throw new \InvalidArgumentException();
                }
            } catch (\InvalidArgumentException) {
                return $page->text('Invalid Data Template request.', 400);
            }
        }

        $state = $page->read(fn(): DataTemplateEditorState => DataTemplateEditorState::fromArray($gateway->find($actor, $id, $viewRrd)), missing: self::NOT_FOUND, also: self::ITEM_NOT_FOUND);
        if ($state instanceof Response) {
            return $state;
        }

        $actionParams = $id === 0 ? [] : (['id' => $id] + ($state->viewRrd > 0 ? ['view_rrd' => $state->viewRrd] : []));
        $form = $forms->create(DataTemplateEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'data_template_create' : 'data_template_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'data_template_create' : 'data_template_edit',
        ]);
        $status = $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $state, $urls): Response {
            $data = $form->getData();
            $revision = is_string($data['revision'] ?? null) && $data['revision'] !== '' ? $data['revision'] : null;
            if ($id > 0 && !ConsolePage::isRevision($revision)) {
                throw new DataTemplateRejected('Invalid Data Template request.');
            }
            $saved = $gateway->save($actor, $id, $state->edit($data), $id === 0 ? null : $revision);

            return $page->redirect($urls->generate('data_template_edit', [
                'id' => $saved['id'],
                'view_rrd' => $saved['rrd_id'],
                'saved' => '1',
            ]));
        }, self::NOT_FOUND, self::STALE, target: TemplateEditorForm::named(...));
        if ($status instanceof Response) {
            return $status;
        }

        $savedNotice = ($query['saved'] ?? null) === '1';
        $itemNotice = in_array($query['item'] ?? null, ['added', 'removed'], true) ? $query['item'] : null;

        return $page->html($request, fn(): string => $twig->render('graphing/data_template_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
            'saved' => $savedNotice,
            'item_notice' => $itemNotice,
        ]), $status);
    }

    #[Route('/templates/data-sources/{id}/items/new', name: 'data_template_item_add', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function addItem(int $id, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), fn(): int => $access->authorize()->id);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $form = $forms->create(DataTemplateRrdActionType::class, null, [
            'action' => $urls->generate('data_template_item_add', ['id' => $id]),
            'csrf_token_id' => 'data_template_rrd_add',
        ]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid() || TemplateEditorForm::hasExtraData($form)) {
            return $page->text('Invalid Data Template request.', 422);
        }
        $revision = $form->getData()['revision'] ?? null;
        if (!ConsolePage::isRevision($revision)) {
            return $page->text('Invalid Data Template request.', 400);
        }

        return $page->act(function () use ($page, $gateway, $actor, $id, $revision, $urls): Response {
            $newRrdId = $gateway->addRrdItem($actor, $id, $revision);

            return $page->redirect($urls->generate('data_template_edit', [
                'id' => $id,
                'view_rrd' => $newRrdId,
                'item' => 'added',
            ]));
        }, self::NOT_FOUND, self::STALE, rejected: 409, uncertain: 'Item creation outcome is uncertain. Reload before retrying.');
    }

    #[Route('/templates/data-sources/{id}/items/{item}/remove', name: 'data_template_item_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function removeItem(int $id, int $item, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), fn(): int => $access->authorize()->id);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX || $item > DataTemplateEdit::ROW_ID_MAX) {
            return $page->text(self::ITEM_NOT_FOUND, 404);
        }
        $state = $page->read(fn(): DataTemplateEditorState => DataTemplateEditorState::fromArray($gateway->find($actor, $id, $item)), missing: self::NOT_FOUND, also: self::ITEM_NOT_FOUND);
        if ($state instanceof Response) {
            return $state;
        }
        if ($state->template === null) {
            return $page->text(self::NOT_FOUND, 404);
        }

        $form = $forms->create(DataTemplateRrdActionType::class, ['revision' => $state->revision], [
            'action' => $urls->generate('data_template_item_remove', ['id' => $id, 'item' => $item]),
            'csrf_token_id' => 'data_template_rrd_remove',
        ]);
        $form->handleRequest($request);
        $blocked = $state->inUse || count($state->rrdTabs) < 2;
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted() && !$blocked) {
            $page->refuseExtraFields($form);
            if ($form->isValid()) {
                $outcome = $page->submit($form, function () use ($page, $form, $gateway, $actor, $id, $item, $urls): Response|int {
                    $revision = $form->getData()['revision'] ?? null;
                    if (!ConsolePage::isRevision($revision)) {
                        $form->addError($page->error('Invalid Data Template request.'));

                        return 422;
                    }
                    $gateway->removeRrdItem($actor, $id, $item, $revision);

                    return $page->redirect($urls->generate('data_template_edit', ['id' => $id, 'item' => 'removed']));
                }, self::ITEM_NOT_FOUND, self::STALE, 'Remove outcome is uncertain. Reload before retrying.', target: static fn(FormInterface $form): FormInterface => $form);
                if ($outcome instanceof Response) {
                    return $outcome;
                }
                $status = $outcome;
            }
        }

        $selectedName = '';
        foreach ($state->rrdTabs as $tab) {
            if ($tab['id'] === $item) {
                $selectedName = $tab['name'];
                break;
            }
        }

        return $page->html($request, fn(): string => $twig->render('graphing/data_template_item_remove.html.twig', [
            'template' => $state->template,
            'item_id' => $item,
            'item_name' => $selectedName,
            'blocked' => $blocked,
            'in_use' => $state->inUse,
            'form' => $form->createView(),
            'cancel_url' => $urls->generate('data_template_edit', ['id' => $id, 'view_rrd' => $item]),
        ]), $status);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
