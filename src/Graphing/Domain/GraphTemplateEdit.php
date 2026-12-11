<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A validated edit of a graph template as the editor posts it: the template's
 * own settings and its graph configuration, each field with the value and
 * whether the template lets a graph override it. Only the shape and grammar are
 * checked here. Whether a value is one the installation offers, how long a
 * stored column allows and which rows the edit may write is checked by the
 * worker that saves, against the legacy definitions and the stored rows.
 */
final readonly class GraphTemplateEdit
{
    /** The longest override value the editor accepts before the worker checks the column. */
    public const int VALUE_LENGTH = 255;
    /** graph_templates_graph.id is an unsigned int. */
    public const int ROW_ID_MAX = 4294967295;
    public const int MAX_PARAMETERS = 64;
    /** The columns of the template and of its graph row that a revision covers. */
    public const array REVISION_COLUMNS = GraphTemplateSelection::REVISION_COLUMNS;

    /**
     * @param int $graphTemplateGraphId the graph_templates_graph row the form was built from; 0 for a new template.
     *        The worker refuses an id that is not the template's own row.
     * @param array<string, array{value: string|bool, override: bool}> $parameters keyed by graph configuration field
     */
    public function __construct(
        public string $name,
        public bool $multiple,
        public bool $testSource,
        public int $graphTemplateGraphId,
        public array $parameters,
    ) {
        if ($graphTemplateGraphId < 0 || $graphTemplateGraphId > self::ROW_ID_MAX) {
            throw new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id');
        }
        self::text($name, 'name', GraphTemplateSelection::NAME_LENGTH);
        if (trim($name) === '') {
            throw new GraphTemplateRejected('Enter a value.', [], 'name');
        }
        if (count($parameters) > self::MAX_PARAMETERS) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        foreach ($parameters as $field => $parameter) {
            if (preg_match('/\A[a-z][a-z_]{0,39}\z/D', $field) !== 1) {
                throw new GraphTemplateRejected('Invalid command.');
            }
            if (is_string($parameter['value'])) {
                self::text($parameter['value'], $field, self::VALUE_LENGTH);
            }
        }
    }

    /**
     * Builds the edit from a decoded payload, refusing anything that is not
     * the expected scalar so a malformed request never reaches the database.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (array_diff(array_keys($data), ['name', 'multiple', 'test_source', 'graph_template_graph_id', 'parameters']) !== []) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        if (!is_string($data['name'] ?? null)) {
            throw new GraphTemplateRejected('Enter single-line text.', [], 'name');
        }
        if (!is_bool($data['multiple'] ?? null) || !is_bool($data['test_source'] ?? null) || !is_int($data['graph_template_graph_id'] ?? null) || !is_array($data['parameters'] ?? null)) {
            throw new GraphTemplateRejected('Invalid command.');
        }
        $parameters = [];
        foreach ($data['parameters'] as $field => $parameter) {
            if (!is_string($field) || !is_array($parameter) || array_diff(array_keys($parameter), ['override', 'value']) !== []
                || !is_bool($parameter['override'] ?? null) || (!is_string($parameter['value'] ?? null) && !is_bool($parameter['value'] ?? null))) {
                throw new GraphTemplateRejected('Invalid command.');
            }
            $parameters[$field] = ['value' => $parameter['value'], 'override' => $parameter['override']];
        }

        return new self(trim($data['name']), $data['multiple'], $data['test_source'], $data['graph_template_graph_id'], $parameters);
    }

    /** @return array<string, mixed> the payload the worker decodes with fromArray() */
    public function toArray(): array
    {
        return ['name' => $this->name, 'multiple' => $this->multiple, 'test_source' => $this->testSource,
            'graph_template_graph_id' => $this->graphTemplateGraphId, 'parameters' => $this->parameters];
    }

    /**
     * The revision of a stored template: a change to the template row or to its graph
     * configuration, by this editor or another writer, makes an open form stale.
     *
     * @param array<string, scalar|null> $row the graph_templates row
     * @param array<string, scalar|null> $graph the template's graph_templates_graph row, empty when there is none
     */
    public static function revision(array $row, array $graph): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[$column] = is_int($value) || is_string($value) ? (string) $value : null;
        }
        ksort($graph);

        return hash('sha256', json_encode(['template' => $values, 'graph' => array_map('strval', array_filter($graph, 'is_scalar'))], JSON_THROW_ON_ERROR));
    }

    private static function text(string $value, string $field, int $length): void
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new GraphTemplateRejected('Enter single-line text.', [], $field);
        }
        if (mb_strlen($value) > $length) {
            throw new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $length], $field);
        }
    }
}
