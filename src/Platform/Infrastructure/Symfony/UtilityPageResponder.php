<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\Platform\Application\ReadModel\UtilityPage;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Symfony\Form\UtilityMaintenanceType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/** Renders what utilities.php would have answered: a plugin's page, or the System Utilities menu. */
final readonly class UtilityPageResponder
{
    public function __construct(private FormFactoryInterface $forms, private UrlGeneratorInterface $urls, private Environment $twig) {}

    public function respond(UtilityPage $page, bool $head): Response
    {
        if ($page->document !== null) {
            // A utilities_action plugin printed the whole page, as before.
            return new ConsoleHomeResponse($head ? '' : $page->document, $page->policies);
        }
        $forms = [];
        foreach (UtilityOperation::cases() as $operation) {
            $forms[$operation->value] = $this->forms->create(UtilityMaintenanceType::class, null, [
                'action' => $this->urls->generate('platform_utility_maintenance', ['operation' => $operation->value]),
            ])->createView();
        }
        $html = $head ? '' : $this->twig->render('platform/utilities.html.twig', ['page' => $page, 'forms' => $forms]);

        // Plugin markup keeps the operator's legacy policy; the menu alone keeps Symfony's.
        return $page->hasPluginMarkup() ? new ConsoleHomeResponse($html, $page->policies) : new Response($html, 200, ['Cache-Control' => 'private, no-store']);
    }
}
