<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\ViewUtilities;
use Kadupul\Platform\Contract\InstallationUpgradeRequired;
use Kadupul\Platform\Domain\Diagnostics\DiagnosticFilters;
use Kadupul\Platform\Domain\Diagnostics\DiagnosticScreen;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Symfony\InstallationContext;
use Kadupul\Platform\Infrastructure\Symfony\UtilityPageResponder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * utilities.php lands here. Old links navigate to the Symfony views that
 * replaced its actions; a maintenance action named in a link opens the menu
 * that posts it, and an old POST is never replayed. The menu, and any action
 * no core workflow owns, go to the utilities_action plugin hook at this URL,
 * so relative links in plugin output resolve as they did.
 */
final readonly class LegacyUtilitiesController
{
    /** The log viewer's filters utilities.php shared with clog.php. */
    private const array LOG_FILTERS = ['page', 'tail_lines', 'message_type', 'filename', 'refresh', 'reverse', 'rfilter'];

    #[Route('/utilities/legacy', name: 'platform_utilities_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, RrdCheckAccess $access, ViewUtilities $utilities, UtilityPageResponder $responder, InstallationContext $installation, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), 401, $headers);
        }
        try {
            $actor = $access->authorize();
            if ($request->isMethod('POST')) {
                return new Response($translator->trans('This System Utilities form has expired. Open System Utilities and submit it again.', [], 'diagnostics'), 409, $headers);
            }
            $query = $request->query->all();
            foreach ($query as $value) {
                if (!is_string($value)) {
                    throw new \InvalidArgumentException('Invalid System Utilities request.');
                }
            }
            /** @var array<string, string> $query */
            $action = $query['action'] ?? '';
            $screen = match ($action) {
                'view_tech' => DiagnosticScreen::fromTechnicalSupportTab($query['tab'] ?? 'summary') ?? DiagnosticScreen::Summary,
                'view_boost_status' => DiagnosticScreen::Boost,
                'view_poller_cache' => DiagnosticScreen::PollerCache,
                'view_snmp_cache' => DiagnosticScreen::DataQueryCache,
                default => null,
            };
            if ($screen !== null) {
                return new RedirectResponse($urls->generate('platform_diagnostics_' . str_replace('-', '_', $screen->value), self::filters($screen, $query)), 302, $headers);
            }
            $route = match ($action) {
                'view_user_log' => 'admin_login_history',
                'view_snmpagent_cache' => 'admin_snmp_objects',
                // The purge flag was a POST from this view; the menu now carries that form.
                'view_snmpagent_events' => array_key_exists('purge', $query) ? 'platform_utilities' : 'admin_snmp_notifications',
                default => null,
            };
            if ($route === null && in_array($action, array_map(static fn(UtilityOperation $operation): string => $operation->legacyAction(), UtilityOperation::cases()), true)) {
                // A maintenance action in a link only opens the menu whose form posts it.
                $route = 'platform_utilities';
            }
            if ($route !== null) {
                return new RedirectResponse($urls->generate($route), 302, $headers);
            }
            if (in_array($action, ['view_logfile', 'clear_logfile', 'purge_logfile'], true)) {
                return new RedirectResponse($installation->path('clog.php') . self::logQuery($action, $query), 302, $headers);
            }
            if ($action === 'ajax_hosts' || $action === 'ajax_hosts_noany') {
                return new JsonResponse($utilities->deviceSuggestions($query['term'] ?? '', $action === 'ajax_hosts'), 200, $headers);
            }
            if (strlen($action) > 255 || preg_match('/[\x00-\x1f\x7f]/', $action) === 1) {
                throw new \InvalidArgumentException('Invalid System Utilities request.');
            }
            // A plugin that claims the action prints the page. As before, an action
            // no plugin claims leaves an empty page rather than the menu.
            $page = $utilities->page($action);
        } catch (RrdCheckAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (\InvalidArgumentException|BadRequestHttpException) {
            // The runner refuses a forwarded query too large for the worker.
            return new Response($translator->trans('Invalid System Utilities request.', [], 'diagnostics'), 400, $headers);
        } catch (InstallationUpgradeRequired $upgrade) {
            // The worker found an outstanding upgrade; open the installer as the legacy page did.
            return new RedirectResponse($upgrade->location(), 302, $headers);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load diagnostics. Reload before retrying.', [], 'diagnostics'), 502, $headers);
        }

        return $responder->respond($page, $request->isMethod('HEAD'));
    }

    /**
     * The filters of an old cache link the Symfony view accepts. Sorting and
     * the remembered-filter flags are not carried; a rows value becomes the
     * nearest supported page size.
     *
     * @param array<string, string> $query
     * @return array<string, string>
     */
    private static function filters(DiagnosticScreen $screen, array $query): array
    {
        if (array_key_exists('clear', $query)) {
            return [];
        }
        $keys = match ($screen) {
            DiagnosticScreen::PollerCache => ['filter', 'page', 'host_id', 'template_id', 'poller_action', 'status'],
            DiagnosticScreen::DataQueryCache => ['filter', 'page', 'host_id', 'snmp_query_id', 'with_index'],
            default => [],
        };
        $filters = array_intersect_key($query, array_flip($keys));
        $rows = $query['rows'] ?? '-1';
        if ($keys !== [] && $rows !== '-1') {
            if (preg_match('/\A[1-9][0-9]{0,4}\z/D', $rows) !== 1) {
                throw new \InvalidArgumentException('Invalid System Utilities request.');
            }
            $filters['rows'] = (string) (array_find([10, 25, 50, 100], static fn(int $size): bool => (int) $rows <= $size) ?? 100);
        }
        if ($filters === []) {
            return [];
        }
        // Validated, and normalized, by the view's own filter rules.
        return DiagnosticFilters::fromQuery($filters, $screen)->query;
    }

    /** @param array<string, string> $query */
    private static function logQuery(string $action, array $query): string
    {
        $parameters = array_intersect_key($query, array_flip(self::LOG_FILTERS));
        if (isset($parameters['filename'])) {
            $parameters['filename'] = basename($parameters['filename']);
        }
        if ($action !== 'view_logfile') {
            // The log viewer asks for confirmation, then purges with a POST.
            // clear_logfile always cleared the main log; purge_logfile named its file.
            $parameters = ['purge' => 'true'] + ($action === 'purge_logfile' ? array_intersect_key($parameters, ['filename' => true]) : []);
        }

        return $parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
