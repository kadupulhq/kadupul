<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Domain\TemplateExchange\ExportFormat;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Infrastructure\Symfony\Form\TemplateExportType;
use Kadupul\Platform\Infrastructure\Symfony\TemplateExchangeGate;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * templates_export.php: choose a template and export it as XML, shown in the
 * page, sent as raw XML, or downloaded. The export runs on a POST with a CSRF
 * token, as the legacy form did.
 */
final readonly class TemplateExportController
{
    #[Route('/templates/export', name: 'platform_template_export', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, TemplateExchangeGate $gate, TemplateExchangeCatalog $catalog, TemplateExchangeWorker $worker, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit(TemplateExchangeGate::EXPORT);
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        $requested = $query['export_type'] ?? ExportType::DeviceTemplate->value;
        $type = is_string($requested) && array_diff(array_keys($query), ['export_type']) === [] ? ExportType::tryFrom($requested) : null;
        if ($type === null) {
            return $gate->refuse('Select a listed template type.', 400);
        }
        try {
            $items = $catalog->exportItems($type);
        } catch (\Throwable) {
            return $gate->refuse('Unable to load the templates. Reload before retrying.', 502);
        }
        $form = $forms->create(TemplateExportType::class, null, [
            'export_type' => $type,
            'items' => $items,
            'type_label' => $translator->trans($type->label(), [], 'template_exchange'),
            'action' => $urls->generate('platform_template_export', ['export_type' => $type->value]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        $exported = null;
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{export_item_id: int, include_deps: bool, output_format: ExportFormat} $data */
            $data = $form->getData();
            try {
                $exported = $worker->export($actor, $type, $data['export_item_id'], $data['include_deps']);
            } catch (TemplateExchangeDenied) {
                return $gate->refuse('Access denied.', 403);
            } catch (\Throwable) {
                $status = 502;
                $form->addError(new FormError($translator->trans('The export failed. Reload before retrying.', [], 'template_exchange')));
            }
            if ($exported !== null) {
                $warning = $translator->trans('WARNING: Export Errors Encountered. Refresh Browser Window for Details!', [], 'template_exchange');
                if ($data['output_format'] === ExportFormat::RawXml) {
                    // Legacy printed the warning line ahead of the XML.
                    return new Response(($exported->errors > 0 ? $warning . "\n" : '') . $exported->xml, 200, TemplateExchangeGate::HEADERS + ['Content-Type' => 'application/xml; charset=UTF-8']);
                }
                if ($data['output_format'] === ExportFormat::Download) {
                    if ($exported->errors === 0) {
                        return new Response($exported->xml, 200, TemplateExchangeGate::HEADERS + [
                            'Content-Type' => 'application/xml; charset=UTF-8',
                            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, self::filename($type, $items[$data['export_item_id']] ?? '')),
                        ]);
                    }
                    $status = 422;
                    $form->addError(new FormError($warning));
                    foreach ($exported->messages as $message) {
                        $form->addError(new FormError($translator->trans($message, [], 'console')));
                    }
                    $exported = null;
                } else {
                    $status = 200;
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('platform/template_export.html.twig', [
            'form' => $form->createView(),
            'type' => $type,
            'types' => ExportType::cases(),
            'exported' => $exported,
        ]), $status, TemplateExchangeGate::HEADERS);
    }

    /** templates_export.php's file name: cacti_<type>_<name cleaned like clean_up_file_name()>.xml. */
    public static function filename(ExportType $type, string $name): string
    {
        $clean = preg_replace('/[\s.]+/', '_', $name) ?? '';
        $clean = preg_replace('/[^a-zA-Z0-9_-]+/', '', $clean) ?? '';
        $clean = preg_replace('/_{2,}/', '_', $clean) ?? '';

        return 'cacti_' . $type->value . '_' . strtolower($clean) . '.xml';
    }
}
