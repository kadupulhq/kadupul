<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\DeviceTemplateEditing;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceTemplateEditType;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceTemplateItemType;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceTemplateRemoveType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The editor of a host_templates.php device template: its name and class and
 * its graph template and data query links. Bulk actions and the list remain
 * legacy. A request is refused for a missing session, a missing realm, a
 * malformed route, a bad form or a bad token before any worker starts, except
 * the read that builds the choices a submission is checked against.
 */
final class DeviceTemplateEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'device_template';
    /** URL segment to the gateway's item kind, and the form label of the kind. */
    private const array KINDS = [
        'graph-templates' => [DeviceTemplateEditorGateway::GRAPH_TEMPLATE, 'Graph Template'],
        'data-queries' => [DeviceTemplateEditorGateway::DATA_QUERY, 'Data Query'],
    ];

    #[Route('/templates/devices/new', name: 'device_template_create', methods: ['GET', 'HEAD', 'POST'])]
    public function create(Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, DeviceTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
            $state = $editing->find(0);
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->text('Device template not found.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        return $this->edit(0, $state, ['name' => '', 'class' => null], $request, $editing, $forms, $twig, $urls, $translator);
    }

    #[Route('/templates/devices/{id}/edit', name: 'device_template_edit', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function update(int $id, Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, DeviceTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
            // The worker refuses an id beyond the column range, which no template can have.
            $state = $id <= DeviceTemplateSettings::ID_MAX ? $editing->find($id) : null;
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->text('Device template not found.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($state === null) {
            return $this->text('Device template not found.', 404, $translator);
        }
        $template = $state['template'];
        if ($template === null) {
            return $this->text('Device template not found.', 404, $translator);
        }

        return $this->edit($id, $state, ['name' => $template['name'], 'class' => $template['class']], $request, $editing, $forms, $twig, $urls, $translator);
    }

    #[Route('/templates/devices/{id}/{kind}/add', name: 'device_template_link', requirements: ['id' => '[1-9][0-9]{0,7}', 'kind' => 'graph-templates|data-queries'], methods: ['POST'])]
    public function link(int $id, string $kind, Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, DeviceTemplateEditing $editing, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
            // The worker refuses an id beyond the column range, which no template can have.
            $state = $id <= DeviceTemplateSettings::ID_MAX ? $editing->find($id) : null;
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->text('Device template not found.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($state === null) {
            return $this->text('Device template not found.', 404, $translator);
        }
        if ($state['template'] === null) {
            return $this->text('Device template not found.', 404, $translator);
        }
        [$type, $label] = self::KINDS[$kind];
        $candidates = $type === DeviceTemplateEditorGateway::GRAPH_TEMPLATE ? $state['available_graph_templates'] : $state['available_data_queries'];
        $form = $forms->create(DeviceTemplateItemType::class, null, ['items' => array_column($candidates, 'name', 'id'), 'item_label' => $label,
            'csrf_token_id' => 'device_template_link_' . $kind, 'action' => $urls->generate('device_template_link', ['id' => $id, 'kind' => $kind])]);
        $form->handleRequest($request);
        $data = $form->isSubmitted() && $form->getExtraData() === [] && $form->isValid() ? $form->getData() : null;
        if (!is_array($data) || !is_int($data['item'] ?? null)) {
            return $this->text('Choose one of the offered items.', 422, $translator);
        }
        $outcome = $this->attempt(static fn() => $editing->link($id, $type, $data['item']), $translator);

        return $outcome ?? new RedirectResponse($urls->generate('device_template_edit', ['id' => $id, 'saved' => 'linked']), 303, self::HEADERS);
    }

    #[Route('/templates/devices/{id}/{kind}/{item}/remove', name: 'device_template_unlink', requirements: ['id' => '[1-9][0-9]{0,7}', 'kind' => 'graph-templates|data-queries', 'item' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function unlink(int $id, string $kind, int $item, Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, DeviceTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            // The grant is checked here, before the worker that reads is started.
            $access->authorize();
            // The worker refuses an id beyond the column range, which no template can have.
            $state = $id <= DeviceTemplateSettings::ID_MAX ? $editing->find($id) : null;
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->text('Device template not found.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        if ($state === null) {
            return $this->text('Device template not found.', 404, $translator);
        }
        if ($state['template'] === null || $item > DeviceTemplateSettings::ID_MAX) {
            return $this->text('Device template not found.', 404, $translator);
        }
        [$type, $label] = self::KINDS[$kind];
        $linked = $type === DeviceTemplateEditorGateway::GRAPH_TEMPLATE ? $state['graph_templates'] : $state['data_queries'];
        $name = array_column($linked, 'name', 'id')[$item] ?? null;
        if ($name === null) {
            return $this->text('The item is not linked to this device template.', 404, $translator);
        }
        $form = $forms->create(DeviceTemplateRemoveType::class, null, ['csrf_token_id' => 'device_template_unlink_' . $kind,
            'action' => $urls->generate('device_template_unlink', ['id' => $id, 'kind' => $kind, 'item' => $item])]);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== [] || !$form->isValid()) {
                return $this->text('The form has expired. Open the page again.', 422, $translator);
            }
            $outcome = $this->attempt(static fn() => $editing->unlink($id, $type, $item), $translator);

            return $outcome ?? new RedirectResponse($urls->generate('device_template_edit', ['id' => $id, 'saved' => 'unlinked']), 303, self::HEADERS);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('inventory/device_template_remove.html.twig', [
            'template' => $state['template'], 'kind' => $kind, 'label' => $label, 'name' => $name, 'form' => $form->createView(),
        ]), 200, self::HEADERS);
    }

    /** An unreachable main database on a collector, or a worker that did not answer. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the device template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /** Runs a change and maps its refusal to a response; null means it was confirmed. */
    private function attempt(\Closure $change, TranslatorInterface $translator): ?Response
    {
        try {
            $change();

            return null;
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DeviceTemplateConflict) {
            return $this->text('The device template changed since you opened this page. Reload before retrying.', 409, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->text('Device template not found.', 404, $translator);
        } catch (DeviceTemplateRejected) {
            return $this->text('Choose one of the offered items.', 422, $translator);
        } catch (\Throwable) {
            return $this->text('Change outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    /**
     * @param array{template: ?array{id: int, name: string, class: string}, revision: string, classes: array<string, string>, graph_templates: list<array{id: int, name: string}>, data_queries: list<array{id: int, name: string}>, available_graph_templates: list<array{id: int, name: string}>, available_data_queries: list<array{id: int, name: string}>} $state
     * @param array<string, string|null> $settings
     */
    private function edit(int $id, array $state, array $settings, Request $request, DeviceTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $form = $forms->create(DeviceTemplateEditType::class, $settings + ['revision' => $state['revision']], [
            'classes' => $state['classes'],
            'action' => $id === 0 ? $urls->generate('device_template_create') : $urls->generate('device_template_edit', ['id' => $id]),
            'csrf_token_id' => $id === 0 ? 'device_template_create' : 'device_template_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                $data = self::data($form);
                try {
                    $change = new DeviceTemplateSettings(is_string($data['name'] ?? null) ? $data['name'] : '', is_string($data['class'] ?? null) ? $data['class'] : '');
                    $saved = $editing->save($id, $change, is_string($data['revision'] ?? null) ? $data['revision'] : '');

                    // Legacy returned to the editor after saving.
                    return new RedirectResponse($urls->generate('device_template_edit', ['id' => $saved['id'], 'saved' => '1']), 303, self::HEADERS);
                } catch (InventoryAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (DeviceTemplateRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (DeviceTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The device template changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (DeviceTemplateNotFound) {
                    return $this->text('Device template not found.', 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }
        $links = [];
        foreach (self::KINDS as $kind => [$type, $label]) {
            $isGraph = $type === DeviceTemplateEditorGateway::GRAPH_TEMPLATE;
            $candidates = $isGraph ? $state['available_graph_templates'] : $state['available_data_queries'];
            $links[$kind] = [
                'label' => $label,
                'linked' => $isGraph ? $state['graph_templates'] : $state['data_queries'],
                'form' => $id === 0 ? null : $forms->create(DeviceTemplateItemType::class, null, ['items' => array_column($candidates, 'name', 'id'), 'item_label' => $label,
                    'csrf_token_id' => 'device_template_link_' . $kind, 'action' => $urls->generate('device_template_link', ['id' => $id, 'kind' => $kind])])->createView(),
            ];
        }
        // Read without InputBag::get(), which throws on arrays.
        $saved = $request->query->all()['saved'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('inventory/device_template_edit.html.twig', [
            'template' => $state['template'],
            'form' => $form->createView(),
            'links' => $links,
            'saved' => in_array($saved, ['1', 'linked', 'unlinked'], true) ? $saved : null,
        ]), $status, self::HEADERS);
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     * @return array<string, mixed>
     */
    private static function data(FormInterface $form): array
    {
        $data = $form->getData();
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The submitted form has no data.');
        }
        $fields = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }

        return $fields;
    }
}
