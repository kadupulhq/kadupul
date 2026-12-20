<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the graphs_new.php shim.
 */
final readonly class LegacyGraphsNewController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const array ROWS = ['-1', '10', '15', '20', '25', '30', '50', '100'];

    #[Route('/graphing/create/legacy', name: 'graph_creation_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load New Graphs. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This New Graphs form has expired. Open New Graphs again and use the form.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid New Graphs link.', 400, $translator);
        }
        if ($action !== '') {
            return $this->text('Open New Graphs and use its current form.', 405, $translator, ['Allow' => 'GET, HEAD']);
        }

        $params = [];
        if (!array_key_exists('clear', $query)) {
            if (is_string($query['host_id'] ?? null) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $query['host_id']) === 1 && (int) $query['host_id'] <= GraphEdit::ID_MAX) {
                $params['host_id'] = $query['host_id'];
            }
            if (is_string($query['graph_type'] ?? null) && preg_match('/\A(?:-2|-1|[1-9][0-9]{0,9})\z/', $query['graph_type']) === 1 && (int) $query['graph_type'] <= GraphEdit::ID_MAX) {
                $params['graph_type'] = $query['graph_type'];
            }
            if (is_string($query['filter'] ?? null) && $query['filter'] !== '' && !str_contains($query['filter'], "\0") && mb_strlen($query['filter'], 'UTF-8') <= 255) {
                $params['filter'] = $query['filter'];
            }
            if (is_string($query['rows'] ?? null) && in_array($query['rows'], self::ROWS, true) && $query['rows'] !== '-1') {
                $params['rows'] = $query['rows'];
            }
        }

        return new RedirectResponse($urls->generate('graph_creation', $params), 302, self::HEADERS);
    }

    /** @param array<string, string> $headers */
    private function text(string $message, int $status, TranslatorInterface $translator, array $headers = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $headers);
    }
}
