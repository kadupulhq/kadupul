<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Port\DataQueryTemplateStore;
use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraph;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Kadupul\Graphing\Domain\DataQuery\DataQueryMapping;
use Kadupul\Graphing\Domain\DataQuery\SuggestionKind;
use Kadupul\Graphing\Infrastructure\Persistence\DataQueryMappingRequired;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataQueryConfirmationType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataQueryGraphType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataQuerySuggestionType;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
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
 * The graph template associations of a data query, which data_queries.php
 * listed under the data query and edited with "item_edit": the association,
 * its data source mappings and its suggested values. Each route
 * authenticates and authorizes realm 13 before it reads anything.
 */
final readonly class DataQueryGraphController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_query';
    private const string XML_MISSING = 'Association Read Only until XML file located';

    public function __construct(
        private ConsoleAccess $console,
        private DataQueryTemplateAccess $access,
        private DataQueryTemplateStore $store,
        private DataQueryXmlFields $xml,
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    #[Route('/data-collection/queries/{id}/graphs', name: 'data_query_graphs', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD'])]
    public function list(int $id, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        try {
            $query = $this->store->findQuery($id);
            if ($query === null) {
                return $this->message('Data query not found.', 404);
            }
            $fields = $this->xml->outputs($id);
            $graphs = $this->store->graphs($id);
        } catch (\Throwable) {
            return $this->message('Unable to load the data query. Reload before retrying.', 502);
        }
        return $this->render($request, 'graphing/data_query_graphs.html.twig', ['query' => $query, 'xml_found' => $fields !== null, 'graphs' => $graphs], 200);
    }

    #[Route('/data-collection/queries/{id}/graphs/new', name: 'data_query_graph_create', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function create(int $id, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        return $this->editor($actor, $id, null, $request);
    }

    #[Route('/data-collection/queries/{id}/graphs/{graphId}/edit', name: 'data_query_graph_edit', requirements: ['id' => '[1-9][0-9]{0,7}', 'graphId' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function edit(int $id, int $graphId, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        return $this->editor($actor, $id, $graphId, $request);
    }

    #[Route('/data-collection/queries/{id}/graphs/{graphId}/delete', name: 'data_query_graph_delete', requirements: ['id' => '[1-9][0-9]{0,7}', 'graphId' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function delete(int $id, int $graphId, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        try {
            $query = $this->store->findQuery($id);
            $graph = $query === null ? null : $this->store->findGraph($id, $graphId);
            if ($query === null || $graph === null) {
                return $this->message(DataQueryTemplateStore::GRAPH_MISSING, 404);
            }
            $used = $this->store->graphsUsing($graphId) > 0;
        } catch (\Throwable) {
            return $this->message('Unable to load the data query. Reload before retrying.', 502);
        }
        $form = $this->forms->create(DataQueryConfirmationType::class, ['revision' => $graph->revision], [
            'revision' => true,
            'action' => $this->urls->generate('data_query_graph_delete', ['id' => $id, 'graphId' => $graphId]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->store->deleteGraph($actor->id, $id, $graphId, self::text($form->get('revision')->getData()));
                return $this->redirect('data_query_graphs', ['id' => $id]);
            } catch (DataQueryTemplateAccessDenied $error) {
                return $this->message('Access denied.', $error->unauthenticated ? 401 : 403);
            } catch (\InvalidArgumentException $error) {
                $status = 409;
                $form->addError(new FormError($this->translator->trans($error->getMessage(), [], self::DOMAIN)));
            } catch (\Throwable) {
                $status = 502;
                $form->addError(new FormError($this->translator->trans('Delete outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
            }
        }
        return $this->render($request, 'graphing/data_query_graph_delete.html.twig', ['query' => $query, 'graph' => $graph, 'used' => $used, 'form' => $form->createView()], $status);
    }

    #[Route('/data-collection/queries/{id}/graphs/{graphId}/suggestions/{kind}/{template}/new', name: 'data_query_suggestion_add', requirements: ['id' => '[1-9][0-9]{0,7}', 'graphId' => '[1-9][0-9]{0,7}', 'kind' => 'graph|data', 'template' => '0|[1-9][0-9]{0,7}'], methods: ['POST'])]
    public function suggest(int $id, int $graphId, string $kind, int $template, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        $kind = SuggestionKind::from($kind);
        if (($kind === SuggestionKind::Graph) !== ($template === 0)) {
            return $this->message(DataQueryTemplateStore::GRAPH_MISSING, 404);
        }
        $form = $this->forms->createNamed(self::suggestionFormName($kind, $template), DataQuerySuggestionType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $form->getExtraData() === []) {
            try {
                $this->store->addSuggestion($actor->id, $id, $graphId, $kind, $template === 0 ? null : $template, self::text($form->get('field')->getData()), self::text($form->get('text')->getData()));
                return $this->redirect('data_query_graph_edit', ['id' => $id, 'graphId' => $graphId]);
            } catch (DataQueryTemplateAccessDenied $error) {
                return $this->message('Access denied.', $error->unauthenticated ? 401 : 403);
            } catch (\InvalidArgumentException $error) {
                $form->addError(new FormError($this->translator->trans($error->getMessage(), [], self::DOMAIN)));
            } catch (\Throwable) {
                $form->addError(new FormError($this->translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
            }
        } elseif ($form->isSubmitted() && $form->getExtraData() !== []) {
            $form->addError(new FormError($this->translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
        }
        return $this->editor($actor, $id, $graphId, $request, [self::suggestionFormName($kind, $template) => $form]);
    }

    #[Route('/data-collection/queries/{id}/graphs/{graphId}/suggestions/{kind}/{valueId}/{operation}', name: 'data_query_suggestion_change', requirements: ['id' => '[1-9][0-9]{0,7}', 'graphId' => '[1-9][0-9]{0,7}', 'kind' => 'graph|data', 'valueId' => '[1-9][0-9]{0,7}', 'operation' => 'up|down|delete'], methods: ['POST'])]
    public function change(int $id, int $graphId, string $kind, int $valueId, string $operation, Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->message('Access denied.', 401);
        }
        try {
            $actor = $this->access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error);
        }
        $form = $this->forms->createNamed('data_query_change', DataQueryConfirmationType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            // A missing or stale token, or any other field, writes nothing.
            return $this->message('This form has expired. Reload the page and try again.', 400);
        }
        try {
            if ($operation === 'delete') {
                $this->store->deleteSuggestion($actor->id, $id, $graphId, SuggestionKind::from($kind), $valueId);
            } else {
                $this->store->moveSuggestion($actor->id, $id, $graphId, SuggestionKind::from($kind), $valueId, $operation === 'up');
            }
        } catch (DataQueryTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403);
        } catch (\InvalidArgumentException $error) {
            return $this->message($error->getMessage(), 404);
        } catch (\Throwable) {
            return $this->message('Save outcome is uncertain. Reload before retrying.', 502);
        }
        return $this->redirect('data_query_graph_edit', ['id' => $id, 'graphId' => $graphId]);
    }

    /** @param array<string, FormInterface<array{field: string, text: string}|null>> $submitted a suggestion form that failed, shown with its errors */
    private function editor(Actor $actor, int $id, ?int $graphId, Request $request, array $submitted = []): Response
    {
        try {
            $query = $this->store->findQuery($id);
            $graph = $query === null || $graphId === null ? null : $this->store->findGraph($id, $graphId);
            if ($query === null || ($graphId !== null && $graph === null)) {
                return $this->message($query === null ? 'Data query not found.' : DataQueryTemplateStore::GRAPH_MISSING, 404);
            }
            $fields = $this->xml->outputs($id);
            if ($fields === null) {
                return $this->message(self::XML_MISSING, 409);
            }
            $templates = $this->store->graphTemplateChoices();
            $dataTemplates = $graph === null ? [] : $this->store->dataTemplates($graph->graphTemplateId);
            $suggestions = $graph === null ? ['graph' => [], 'data' => []] : $this->store->suggestions($graph->id);
        } catch (\Throwable) {
            return $this->message('Unable to load the data query. Reload before retrying.', 502);
        }
        $sources = [];
        $mappings = [];
        foreach ($dataTemplates as $template) {
            foreach ($template['sources'] as $source) {
                $key = 's' . $template['id'] . '_' . $source['id'];
                $sources[$key] = $source['name'];
                $stored = $graph?->fieldOf($template['id'], $source['id']);
                // An unmapped data source starts on the column of its own name, as data_queries.php offered it.
                $mappings[$key] = ['enabled' => $stored !== null, 'field' => $stored ?? (isset($fields[$source['name']]) ? $source['name'] : null)];
            }
        }
        $form = $this->forms->create(DataQueryGraphType::class, [
            'name' => $graph->name ?? '',
            'graph_template_id' => $graph?->graphTemplateId,
            'revision' => $graph->revision ?? '',
            'mappings' => $mappings,
        ], [
            'graph_templates' => $templates,
            'sources' => $sources,
            'fields' => $fields,
            'action' => $graph === null ? $this->urls->generate('data_query_graph_create', ['id' => $id]) : $this->urls->generate('data_query_graph_edit', ['id' => $id, 'graphId' => $graph->id]),
        ]);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($submitted === []) {
            $form->handleRequest($request);
            $saved = $this->save($actor, $id, $graph, $form, $dataTemplates);
            if ($saved instanceof Response) {
                return $saved;
            }
            $status = $saved ?? $status;
        }
        $suggestionForms = [];
        if ($graph !== null) {
            $suggestionForms[self::suggestionFormName(SuggestionKind::Graph, 0)] = null;
            foreach ($dataTemplates as $template) {
                $suggestionForms[self::suggestionFormName(SuggestionKind::DataSource, $template['id'])] = null;
            }
            foreach (array_keys($suggestionForms) as $name) {
                $suggestionForms[$name] = ($submitted[$name] ?? $this->forms->createNamed($name, DataQuerySuggestionType::class))->createView();
            }
        }
        return $this->render($request, 'graphing/data_query_graph_edit.html.twig', [
            'query' => $query,
            'graph' => $graph,
            'data_templates' => $dataTemplates,
            'suggestions' => $suggestions,
            'suggestion_forms' => $suggestionForms,
            'form' => $form->createView(),
        ], $status);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     * @param list<array{id: int, name: string, sources: list<array{id: int, name: string}>}> $dataTemplates
     * @return Response|int|null a redirect or denial, the status of a refused save, or null when nothing was submitted
     */
    private function save(Actor $actor, int $id, ?DataQueryGraph $graph, FormInterface $form, array $dataTemplates): Response|int|null
    {
        if (!$form->isSubmitted()) {
            return null;
        }
        if ($form->getExtraData() !== []) {
            $form->addError(new FormError($this->translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
        }
        if (!$form->isValid()) {
            return 422;
        }
        $templateId = $form->get('graph_template_id')->getData();
        try {
            $mappings = [];
            // A changed graph template drops the mappings; the new template's data sources are mapped after the save.
            if ($graph !== null && $templateId === $graph->graphTemplateId) {
                foreach ($dataTemplates as $template) {
                    foreach ($template['sources'] as $source) {
                        $row = $form->get('mappings')->get('s' . $template['id'] . '_' . $source['id']);
                        if ($row->get('enabled')->getData() === true) {
                            $mappings[] = new DataQueryMapping($template['id'], $source['id'], self::text($row->get('field')->getData()));
                        }
                    }
                }
            }
            $change = new DataQueryGraphChange(self::text($form->get('name')->getData()), is_int($templateId) ? $templateId : 0, $mappings);
            $saved = $this->store->saveGraph($actor->id, $id, $graph?->id, $change, $graph?->revision === null ? null : self::text($form->get('revision')->getData()));
            return $this->redirect('data_query_graph_edit', ['id' => $id, 'graphId' => $saved]);
        } catch (DataQueryTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403);
        } catch (DataQueryMappingRequired $error) {
            $form->addError(new FormError($this->translator->trans($error->getMessage(), ['%name%' => $error->dataSource], self::DOMAIN)));
            return 422;
        } catch (\InvalidArgumentException $error) {
            $form->addError(new FormError($this->translator->trans($error->getMessage(), [], self::DOMAIN)));
            return in_array($error->getMessage(), [DataQueryTemplateStore::STALE, DataQueryTemplateStore::GRAPH_IN_USE, DataQueryTemplateStore::GRAPH_MISSING], true) ? 409 : 422;
        } catch (\Throwable) {
            $form->addError(new FormError($this->translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
            return 502;
        }
    }

    private static function suggestionFormName(SuggestionKind $kind, int $template): string
    {
        return $kind === SuggestionKind::Graph ? 'suggestion_graph' : 'suggestion_data_' . $template;
    }

    private function refused(\Throwable $error): Response
    {
        return $error instanceof DataQueryTemplateAccessDenied
            ? $this->message('Access denied.', $error->unauthenticated ? 401 : 403)
            : $this->message('Unable to load the data query. Reload before retrying.', 502);
    }

    /** @param array<string, mixed> $context */
    private function render(Request $request, string $template, array $context, int $status): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render($template, $context), $status, self::HEADERS);
    }

    /** @param array<string, int> $parameters */
    private function redirect(string $route, array $parameters): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), 303, self::HEADERS);
    }

    private function message(string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
