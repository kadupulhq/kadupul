<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateEditorState;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateEditType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateRrdActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyRequestId;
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

final readonly class DataTemplateEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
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
                return $this->text('Invalid Data Template request.', 400, $translator);
            }
        }

        try {
            $state = DataTemplateEditorState::fromArray($gateway->find($actor, $id, $viewRrd));
        } catch (DataTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataTemplateNotFound $error) {
            return $this->text($error->getMessage() === self::ITEM_NOT_FOUND ? self::ITEM_NOT_FOUND : self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $actionParams = $id === 0 ? [] : (['id' => $id] + ($state->viewRrd > 0 ? ['view_rrd' => $state->viewRrd] : []));
        $form = $forms->create(DataTemplateEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'data_template_create' : 'data_template_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'data_template_create' : 'data_template_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $revision = is_string($data['revision'] ?? null) && $data['revision'] !== '' ? $data['revision'] : null;
                    if ($id > 0 && ($revision === null || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1)) {
                        throw new DataTemplateRejected('Invalid Data Template request.');
                    }
                    $saved = $gateway->save($actor, $id, $state->edit($data), $id === 0 ? null : $revision);

                    return new RedirectResponse($urls->generate('data_template_edit', [
                        'id' => $saved['id'],
                        'view_rrd' => $saved['rrd_id'],
                        'saved' => '1',
                    ]), 303, self::HEADERS);
                } catch (DataTemplateAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (DataTemplateRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (DataTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (DataTemplateNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }

        $savedNotice = ($query['saved'] ?? null) === '1';
        $itemNotice = in_array($query['item'] ?? null, ['added', 'removed'], true) ? $query['item'] : null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_template_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
            'saved' => $savedNotice,
            'item_notice' => $itemNotice,
        ]), $status, self::HEADERS);
    }

    #[Route('/templates/data-sources/{id}/items/new', name: 'data_template_item_add', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function addItem(int $id, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $form = $forms->create(DataTemplateRrdActionType::class, null, [
            'action' => $urls->generate('data_template_item_add', ['id' => $id]),
            'csrf_token_id' => 'data_template_rrd_add',
        ]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid() || TemplateEditorForm::hasExtraData($form)) {
            return $this->text('Invalid Data Template request.', 422, $translator);
        }
        $revision = $form->getData()['revision'] ?? null;
        if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid Data Template request.', 400, $translator);
        }
        try {
            $newRrdId = $gateway->addRrdItem($actor, $id, $revision);

            return new RedirectResponse($urls->generate('data_template_edit', [
                'id' => $id,
                'view_rrd' => $newRrdId,
                'item' => 'added',
            ]), 303, self::HEADERS);
        } catch (DataTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataTemplateNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataTemplateConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (DataTemplateRejected $error) {
            return new Response($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN), 409, self::HEADERS);
        } catch (\Throwable) {
            return $this->text('Item creation outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    #[Route('/templates/data-sources/{id}/items/{item}/remove', name: 'data_template_item_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function removeItem(int $id, int $item, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataTemplateSelection::ID_MAX || $item > DataTemplateEdit::ROW_ID_MAX) {
            return $this->text(self::ITEM_NOT_FOUND, 404, $translator);
        }
        try {
            $state = DataTemplateEditorState::fromArray($gateway->find($actor, $id, $item));
        } catch (DataTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataTemplateNotFound $error) {
            return $this->text($error->getMessage() === self::ITEM_NOT_FOUND ? self::ITEM_NOT_FOUND : self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($state->template === null) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }

        $form = $forms->create(DataTemplateRrdActionType::class, ['revision' => $state->revision], [
            'action' => $urls->generate('data_template_item_remove', ['id' => $id, 'item' => $item]),
            'csrf_token_id' => 'data_template_rrd_remove',
        ]);
        $form->handleRequest($request);
        $blocked = $state->inUse || count($state->rrdTabs) < 2;
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted() && !$blocked) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                $revision = $form->getData()['revision'] ?? null;
                if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                    $form->addError(new FormError($translator->trans('Invalid Data Template request.', [], self::DOMAIN)));
                } else {
                    try {
                        $gateway->removeRrdItem($actor, $id, $item, $revision);

                        return new RedirectResponse($urls->generate('data_template_edit', [
                            'id' => $id,
                            'item' => 'removed',
                        ]), 303, self::HEADERS);
                    } catch (DataTemplateAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (DataTemplateNotFound) {
                        return $this->text(self::ITEM_NOT_FOUND, 404, $translator);
                    } catch (DataTemplateConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (DataTemplateRejected $error) {
                        $form->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Remove outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        $selectedName = '';
        foreach ($state->rrdTabs as $tab) {
            if ($tab['id'] === $item) {
                $selectedName = $tab['name'];
                break;
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_template_item_remove.html.twig', [
            'template' => $state->template,
            'item_id' => $item,
            'item_name' => $selectedName,
            'blocked' => $blocked,
            'in_use' => $state->inUse,
            'form' => $form->createView(),
            'cancel_url' => $urls->generate('data_template_edit', ['id' => $id, 'view_rrd' => $item]),
        ]), $status, self::HEADERS);
    }

    private function authorize(ConsoleAccess $console, DataTemplateAccess $access, TranslatorInterface $translator): int|Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            return $access->authorize()->id;
        } catch (DataTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
