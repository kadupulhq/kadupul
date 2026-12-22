<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphCreationGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\GraphValuesRejected;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphCreationController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const array ROW_CHOICES = [10, 15, 20, 25, 30, 50, 100];
    private const string UNAVAILABLE = 'Unable to load New Graphs. Reload before retrying.';

    #[Route('/graphing/create', name: 'graph_creation', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function index(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphCreationGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }

        $query = $request->query->all();
        $hostExplicit = array_key_exists('host_id', $query);
        $hostId = $hostExplicit ? self::parseOptionalId($query['host_id'], GraphEdit::ID_MAX) : null;
        if ($hostExplicit && $hostId === null) {
            return $this->text('Invalid New Graphs request.', 400, $translator);
        }
        $graphType = null;
        if (array_key_exists('graph_type', $query)) {
            $gtRaw = is_int($query['graph_type']) ? (string) $query['graph_type'] : $query['graph_type'];
            if (!is_string($gtRaw) || preg_match('/\A(?:-2|-1|[1-9][0-9]{0,9})\z/', $gtRaw) !== 1 || (int) $gtRaw > GraphEdit::ID_MAX) {
                return $this->text('Invalid New Graphs request.', 400, $translator);
            }
            $graphType = (int) $gtRaw;
        }
        $filter = $query['filter'] ?? '';
        if (!is_string($filter) || str_contains($filter, "\0") || !mb_check_encoding($filter, 'UTF-8') || mb_strlen($filter, 'UTF-8') > 255) {
            return $this->text('Invalid New Graphs request.', 400, $translator);
        }
        $rowsRaw = $query['rows'] ?? '-1';
        if (is_int($rowsRaw)) {
            $rowsRaw = (string) $rowsRaw;
        }
        if (!is_string($rowsRaw) || ($rowsRaw !== '-1' && (preg_match('/\A[1-9][0-9]{0,2}\z/', $rowsRaw) !== 1 || !in_array((int) $rowsRaw, self::ROW_CHOICES, true)))) {
            return $this->text('Invalid New Graphs request.', 400, $translator);
        }
        $rows = (int) $rowsRaw;

        $queryPages = [];
        // PHP makes a numeric parameter name an integer, which preg_match() does not take.
        foreach (array_map(strval(...), array_keys($query)) as $name) {
            if (preg_match('/\Apage([1-9][0-9]{0,9})\z/', $name, $m) === 1) {
                $pStr = is_int($query[$name]) ? (string) $query[$name] : $query[$name];
                if (!is_string($pStr) || preg_match('/\A[1-9][0-9]{0,4}\z/', $pStr) !== 1) {
                    return $this->text('Invalid New Graphs request.', 400, $translator);
                }
                $queryPages[(int) $m[1]] = (int) $pStr;
            }
        }

        $errorMessage = null;
        $prompts = [];
        $refused = [];
        $retype = [];
        $pendingTemplates = [];
        $pendingQueries = [];
        $status = 200;

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $token = $post['_token'] ?? null;
            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_creation_create', $token))) {
                return $this->text('Invalid New Graphs request.', 422, $translator);
            }
            // Every form sends the device; a missing one is not the None device.
            $postHost = self::parseOptionalId($post['host_id'] ?? null, GraphEdit::ID_MAX);
            if ($postHost === null) {
                return $this->text('Invalid New Graphs request.', 422, $translator);
            }
            $hostId = $postHost;
            $graphTypes = is_array($post['sgg'] ?? null) ? $post['sgg'] : [];

            if (array_key_exists('default_query', $post)) {
                // The button of a Data Query stores the graph type that is selected next to it.
                $queryId = self::parseOptionalId($post['default_query'], GraphEdit::ID_MAX) ?? 0;
                $choice = GraphCreationPreference::query($queryId, self::parseOptionalId($graphTypes[$queryId] ?? null, GraphEdit::ID_MAX) ?? 0);

                return $this->savePreference($choice, $hostId, $actor, $gateway, $urls, $translator);
            }

            $templateIds = [];
            if (isset($post['cg_g']) && is_scalar($post['cg_g'])) {
                $cgg = self::parseOptionalId((string) $post['cg_g'], GraphEdit::ID_MAX);
                if ($cgg !== null && $cgg > 0) {
                    $templateIds[] = $cgg;
                }
            }
            if (is_array($post['templates'] ?? null)) {
                foreach ($post['templates'] as $tidRaw) {
                    $tid = self::parseOptionalId($tidRaw, GraphEdit::ID_MAX);
                    if ($tid !== null && $tid > 0) {
                        $templateIds[] = $tid;
                    }
                }
            }
            $templateIds = array_values(array_unique($templateIds));

            $selectedQueries = [];
            if (is_array($post['queries'] ?? null)) {
                foreach ($post['queries'] as $qidKey => $indexesRaw) {
                    $qid = self::parseOptionalId((string) $qidKey, GraphEdit::ID_MAX);
                    if ($qid === null || $qid < 1 || !is_array($indexesRaw)) {
                        continue;
                    }
                    $sqgId = self::parseOptionalId($graphTypes[$qid] ?? '0', GraphEdit::ID_MAX);
                    if ($sqgId === null || $sqgId < 1) {
                        continue;
                    }
                    $cleanIndexes = [];
                    foreach ($indexesRaw as $enc) {
                        if (is_string($enc) && preg_match('/\A[a-f0-9]{32}\z/', $enc) === 1) {
                            $cleanIndexes[] = $enc;
                        }
                    }
                    if ($cleanIndexes !== []) {
                        $selectedQueries[$qid] = ['graph_type_id' => $sqgId, 'indexes' => array_values(array_unique($cleanIndexes))];
                    }
                }
            }

            $overrides = [];
            if (is_array($post['overrides'] ?? null)) {
                foreach ($post['overrides'] as $ok => $ov) {
                    if (is_string($ok) && is_scalar($ov) && !str_contains((string) $ov, "\0")) {
                        $overrides[$ok] = (string) $ov;
                    }
                }
            }
            $overridesSubmitted = ($post['overrides_submitted'] ?? '') === '1';

            try {
                $outcome = $gateway->create($actor->id, $postHost, $templateIds, $selectedQueries, $overrides, $overridesSubmitted);
                if ($outcome['prompts'] !== []) {
                    $prompts = $outcome['prompts'];
                    $pendingTemplates = $templateIds;
                    $pendingQueries = $selectedQueries;
                    $status = 200;
                } else {
                    return new RedirectResponse(
                        $urls->generate('graph_creation', ['host_id' => $postHost, 'created' => $outcome['created']]),
                        303,
                        self::HEADERS,
                    );
                }
            } catch (AggregateTemplateAccessDenied $error) {
                return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
            } catch (GraphValuesRejected $error) {
                $errorMessage = $translator->trans($error->getMessage(), [], self::DOMAIN);
                $prompts = $error->prompts;
                $refused = $error->refused;
                $retype = $error->retype;
                $pendingTemplates = $templateIds;
                $pendingQueries = $selectedQueries;
            } catch (GraphRejected $error) {
                $errorMessage = $translator->trans($error->getMessage(), $error->parameters, self::DOMAIN);
            } catch (\Throwable) {
                $status = 502;
                $errorMessage = $translator->trans('Graph creation outcome is uncertain. Reload before retrying.', [], self::DOMAIN);
            }
        }

        try {
            try {
                $catalog = $gateway->catalog($actor->id, $hostId, $graphType, $filter, $rows, $queryPages);
            } catch (AggregateTemplateAccessDenied $error) {
                if ($error->unauthenticated || $request->isMethod('POST') || $hostId === null || $hostId === 0) {
                    throw $error;
                }
                // As the old page did for a device the user may not use: say so and
                // show the first permitted one.
                $errorMessage = $translator->trans('Access denied.', [], self::DOMAIN);
                $catalog = $gateway->catalog($actor->id, null, $graphType, $filter, $rows, $queryPages);
            }
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $createdParam = $query['created'] ?? null;
        $createdCount = is_string($createdParam) && preg_match('/\A[0-9]{1,5}\z/', $createdParam) === 1 ? (int) $createdParam : null;
        $reloaded = ($query['reloaded'] ?? '') === '1';
        $prefSaved = ($query['saved'] ?? '') === '1';

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_create.html.twig', [
            'catalog' => $catalog,
            'rowChoices' => self::ROW_CHOICES,
            'errorMessage' => $errorMessage,
            'prompts' => $prompts,
            'refused' => $refused,
            'retype' => $retype,
            'pendingTemplates' => $pendingTemplates,
            'pendingQueries' => $pendingQueries,
            'createdCount' => $createdCount,
            'reloaded' => $reloaded,
            'prefSaved' => $prefSaved,
        ]), $status, self::HEADERS);
    }

    #[Route('/graphing/create/reload', name: 'graph_creation_reload', defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function reload(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphCreationGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $hostId = self::parseOptionalId($post['host_id'] ?? '', GraphEdit::ID_MAX);
        $queryId = self::parseOptionalId($post['query_id'] ?? '', GraphEdit::ID_MAX);
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_creation_reload', $token))
            || $hostId === null || $hostId < 1 || $queryId === null || $queryId < 1) {
            return $this->text('Invalid New Graphs request.', 422, $translator);
        }
        try {
            $ran = $gateway->reloadQuery($actor->id, $hostId, $queryId);

            return new RedirectResponse($urls->generate('graph_creation', ['host_id' => $hostId] + ($ran ? ['reloaded' => '1'] : [])), 303, self::HEADERS);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound $error) {
            return $this->text($error->getMessage(), 404, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    #[Route('/graphing/create/preferences', name: 'graph_creation_preferences', defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function preferences(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphCreationGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_creation_preference', $token))) {
            return $this->text('Invalid New Graphs request.', 422, $translator);
        }
        $hostId = self::parseOptionalId($post['host_id'] ?? '0', GraphEdit::ID_MAX) ?? 0;
        $choice = null;
        $rowsRaw = is_scalar($post['rows'] ?? null) ? (string) $post['rows'] : '0';
        $typeRaw = is_scalar($post['graph_type'] ?? null) ? (string) $post['graph_type'] : '0';
        if (preg_match('/\A(?:-1|[1-9][0-9]{0,2})\z/', $rowsRaw) === 1 && preg_match('/\A(?:-2|-1|[1-9][0-9]{0,9})\z/', $typeRaw) === 1) {
            $choice = GraphCreationPreference::filters((int) $rowsRaw, (int) $typeRaw, self::ROW_CHOICES);
        }

        return $this->savePreference($choice, $hostId, $actor, $gateway, $urls, $translator);
    }

    private function savePreference(?GraphCreationPreference $choice, int $hostId, Actor $actor, GraphCreationGateway $gateway, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($choice === null) {
            return $this->text('Invalid New Graphs request.', 422, $translator);
        }

        try {
            $gateway->savePreference($actor->id, $choice);

            return new RedirectResponse($urls->generate('graph_creation', ['host_id' => $hostId, 'saved' => '1']), 303, self::HEADERS);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphRejected $error) {
            return $this->text($error->getMessage(), 422, $translator);
        } catch (\Throwable) {
            return $this->text('Save outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    private function authorize(ConsoleAccess $console, AggregateTemplateEditorAccess $access, TranslatorInterface $translator): Actor|Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            return $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    private static function parseOptionalId(mixed $raw, int $max): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > $max) {
            return null;
        }

        return (int) $raw;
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
