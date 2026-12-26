<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConsolePageMessages;

use Symfony\Component\Yaml\Yaml;

// ConsolePage translates the messages it is handed as variables, which translation:extract
// cannot see, so TranslationExtractionTest does not reach them. This holds each page's
// English catalog to the ones it gives ConsolePage.

const DENIED = 'Access denied.';
const EXTRA_FIELDS = 'Unexpected fields were submitted.';
const TOO_MANY = 'Select up to %count% rows at a time.';
const SAVE_UNCERTAIN = 'Save outcome is uncertain. Reload before retrying.';
const ACTION_UNCERTAIN = 'Action outcome is uncertain. Reload before retrying.';

dataset('pages', function (): iterable {
    yield 'data_source' => ['data_source', [
        DENIED, EXTRA_FIELDS, TOO_MANY, SAVE_UNCERTAIN, ACTION_UNCERTAIN,
        'Unable to load Data Sources. Reload before retrying.',
        'Invalid Data Source request.', 'Invalid Data Source selection.',
    ]];
    yield 'graph' => ['graph', [
        DENIED, EXTRA_FIELDS, TOO_MANY, SAVE_UNCERTAIN, ACTION_UNCERTAIN,
        'Unable to load Graphs. Reload before retrying.', 'Unable to load New Graphs. Reload before retrying.',
        'Invalid Graph request.', 'Invalid Graph selection.', 'Invalid Graph item request.',
    ]];
    yield 'aggregate_graph' => ['aggregate_graph', [
        DENIED, EXTRA_FIELDS, SAVE_UNCERTAIN,
        'Unable to load Aggregate Graphs. Reload before retrying.', 'Invalid Aggregate Graph request.',
        'The aggregate graph could not be regenerated, so nothing was saved. Try again.',
        'Aggregate graph regeneration failed, so no changes were saved. Try again.',
        'Operation outcome is uncertain. Reload before retrying.',
    ]];
    yield 'data_template' => ['data_template', [
        DENIED, EXTRA_FIELDS, SAVE_UNCERTAIN,
        'Unable to load the Data Template. Reload before retrying.', 'Invalid Data Template request.',
        'Unable to load the selected Data Templates. Reload before retrying.',
        'The selected Data Templates changed since you opened this page. Reload before retrying.',
    ]];
    yield 'graph_template' => ['graph_template', [
        DENIED, EXTRA_FIELDS, SAVE_UNCERTAIN, 'Unable to load the Graph Template. Reload before retrying.',
    ]];
    yield 'tree' => ['tree', [DENIED, 'Unable to load the tree. Reload before retrying.']];
});

test('the page catalog holds its messages', function (string $domain, array $messages): void {
    $catalog = Yaml::parseFile(__DIR__ . '/../../config/translations/' . $domain . '.en.yaml');
    expect($catalog)->toBeArray();

    expect(array_values(array_diff($messages, array_map(strval(...), array_keys($catalog)))))->toBe([], $domain . '.en.yaml');
})->with('pages');

test('an uncertain action is reported in french', function (): void {
    foreach (['data_source', 'graph', 'user_admin', 'user_domain', 'user_group'] as $domain) {
        $catalog = Yaml::parseFile(__DIR__ . '/../../config/translations/' . $domain . '.fr.yaml');
        expect($catalog)->toBeArray()
            ->and($catalog[ACTION_UNCERTAIN] ?? null)->toBe('Le résultat de l’action est incertain. Rechargez avant de réessayer.', $domain);
    }
});
