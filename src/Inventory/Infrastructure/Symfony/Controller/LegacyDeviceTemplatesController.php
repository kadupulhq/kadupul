<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the host_templates.php shim. It maps the old
 * list, edit and removal links to the current routes and never replays a
 * mutation: a posted form gets 409 and a changing action given in the URL 405.
 */
final readonly class LegacyDeviceTemplatesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'device_template';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'class', 'graph_template', 'has_hosts'];
    /** The old list named its sortable columns by table prefix. */
    private const array SORT_ALIASES = ['ht.class' => 'device_class', 'ht.id' => 'id'];

    #[Route('/templates/devices/legacy', name: 'device_template_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (InventoryAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the device template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        // Never replay a legacy mutation or interpret a serialized selection.
        if ($request->isMethod('POST')) {
            return $this->text('This Device Template form has expired. Open the device templates again and use their current forms.', 409, $translator);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid device template link.', 400, $translator);
        }
        try {
            return match ($action) {
                '', 'list' => $this->list($query, $urls),
                'edit' => $this->target($urls, $query['id'] ?? '', null, '', true),
                'item_remove_gt_confirm' => $this->target($urls, $query['host_template_id'] ?? '', $query['id'] ?? '', 'graph-templates', false),
                'item_remove_dq_confirm' => $this->target($urls, $query['host_template_id'] ?? '', $query['id'] ?? '', 'data-queries', false),
                default => $this->text('Open Device Templates and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid device template link.', 400, $translator);
        }
    }

    /** @param array<mixed> $query */
    private function list(array $query, UrlGeneratorInterface $urls): Response
    {
        // Only the parameters the Symfony list offers are carried over, and only those the old link names: a filter it leaves
        // out stays absent, so the remembered value or the configured default still decides it. The old page's clear flag becomes
        // the list's own; its header flag is dropped.
        if (in_array($query['clear'] ?? null, ['true', '1'], true)) {
            return new RedirectResponse($urls->generate('admin_device_templates', ['clear' => '1']), 302, self::HEADERS);
        }
        $filters = [];
        foreach (self::LIST_KEYS as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = $query[$key];
            }
        }
        if (is_string($filters['sort_column'] ?? null)) {
            $filters['sort_column'] = self::SORT_ALIASES[$filters['sort_column']] ?? $filters['sort_column'];
        }
        // The old page accepted any sort column; the native list refuses one it does not show.
        $screen = ListScreen::DeviceTemplates;
        $parsed = ListFilters::fromColumns($screen->columns(), $filters, $screen->defaultSortColumn(), $screen->defaultSortDirection(), extras: $screen->extraFilters());

        return new RedirectResponse($urls->generate('admin_device_templates', array_intersect_key($parsed->query(), $filters)), 302, self::HEADERS);
    }

    /**
     * An empty or zero template opens the new-template form for an edit and the list for a removal, as the old page did.
     *
     * @throws \InvalidArgumentException for an id that is not a template id
     */
    private function target(UrlGeneratorInterface $urls, mixed $template, mixed $item, string $kind, bool $edit): Response
    {
        $template = self::id($template);
        if ($template === 0) {
            return new RedirectResponse($urls->generate($edit ? 'device_template_create' : 'admin_device_templates'), 302, self::HEADERS);
        }
        $item = $edit ? 0 : self::id($item);
        if ($item === 0) {
            return new RedirectResponse($urls->generate('device_template_edit', ['id' => $template]), 302, self::HEADERS);
        }

        return new RedirectResponse($urls->generate('device_template_unlink', ['id' => $template, 'kind' => $kind, 'item' => $item]), 302, self::HEADERS);
    }

    /** @throws \InvalidArgumentException */
    private static function id(mixed $value): int
    {
        if ($value === '' || $value === '0') {
            return 0;
        }
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,7}\z/D', $value) !== 1 || (int) $value > DeviceTemplateSettings::ID_MAX) {
            throw new \InvalidArgumentException('Invalid id.');
        }

        return (int) $value;
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
