<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TranslationGlossary;

// Validates the canonical multilingual terminology glossary (locales/glossary.json)
// against the shipped locale manifest (locales/catalogs.json).

const ROOT = __DIR__ . '/../..';
/** @var list<string> */
const REQUIRED_IMMUTABLE_TOKENS = [
    'Kadupul',
    'OID',
    'RRDtool',
    'SNMP',
    'SQL',
];
/** @var list<string> */
const REQUIRED_TERMS = [
    'CDEF',
    'Data Source',
    'Flush',
    'Graph Template',
    'Heartbeat',
    'Poller',
    'RRA',
    'RRD',
    'Step',
    'Threshold',
    'VDEF',
];
const FORBIDDEN_CHARS = '/[\p{Cc}\x{200B}\x{200E}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{0640}\x{00AD}]/u';
const HTML_ENTITY = '/&(?:#\d+|#[xX][0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]*);/';

test('glossary schema locale coverage scripts and immutable tokens', function (): void {
    $catalogs = json_decode((string) file_get_contents(ROOT . '/locales/catalogs.json'), true, 16, JSON_THROW_ON_ERROR);
    $glossary = json_decode((string) file_get_contents(ROOT . '/locales/glossary.json'), true, 16, JSON_THROW_ON_ERROR);

    expect($catalogs)->toBeArray()
        ->and($glossary)->toBeArray()
        ->and($glossary['version'] ?? null)->toBe(1)
        ->and($glossary['source_locale'] ?? null)->toBe($catalogs['source_fallback'] ?? null);

    $declaredLocales = $catalogs['translated_locales'] ?? null;
    $scripts = $catalogs['scripts'] ?? null;
    expect($declaredLocales)->toBeArray()
        ->and($scripts)->toBeArray();

    $expectedLocales = array_merge([$catalogs['source_fallback']], $declaredLocales);
    sort($expectedLocales);

    // Validate immutable technical and brand tokens.
    $immutable = $glossary['immutable_tokens'] ?? null;
    expect($immutable)->toBeArray();
    foreach (REQUIRED_IMMUTABLE_TOKENS as $token) {
        \PHPUnit\Framework\Assert::assertArrayHasKey($token, $immutable, 'Missing required immutable token: ' . $token);
        expect($immutable[$token])->toBeString()
            ->and(trim($immutable[$token]))->not->toBe('');
    }

    // Validate core domain terms.
    $terms = $glossary['terms'] ?? null;
    expect($terms)->toBeArray();
    foreach (REQUIRED_TERMS as $term) {
        \PHPUnit\Framework\Assert::assertArrayHasKey($term, $terms, 'Missing required glossary term: ' . $term);
    }

    $problems = [];
    foreach ($terms as $term => $entry) {
        expect($term)->toBeString()
            ->and($entry)->toBeArray('Glossary entry must be an object: ' . $term);
        $description = $entry['description'] ?? null;
        expect($description)->toBeString($term . ' must have a description')
            ->and(trim($description))->not->toBe('', $term . ' description cannot be blank');

        $translations = $entry['translations'] ?? null;
        expect($translations)->toBeArray($term . ' must define translations');

        $actualLocales = array_keys($translations);
        sort($actualLocales);
        expect($actualLocales)->toBe($expectedLocales, $term . ' locale coverage differs from locales/catalogs.json')
            ->and($translations['en-US'] ?? null)->toBe($term, $term . ' en-US entry must match the canonical term');

        foreach ($translations as $locale => $value) {
            expect($locale)->toBeString()
                ->and($value)->toBeString($term . ' [' . $locale . '] must be a string');
            if (trim($value) === '' || $value !== trim($value)) {
                $problems[] = $term . ' [' . $locale . ']: blank or untrimmed value';
                continue;
            }
            if (preg_match(FORBIDDEN_CHARS, $value) === 1) {
                $problems[] = $term . ' [' . $locale . ']: contains control or forbidden invisible character';
            }
            if (preg_match(HTML_ENTITY, $value) === 1) {
                $problems[] = $term . ' [' . $locale . ']: contains an HTML entity';
            }
            if (preg_match('/\bcacti\b/i', $value) === 1) {
                $problems[] = $term . ' [' . $locale . ']: references Cacti instead of Kadupul';
            }
            $allowedScripts = $scripts[$locale] ?? [];
            expect($allowedScripts)->toBeArray();
            $scriptPatterns = [];
            foreach ($allowedScripts as $script) {
                expect($script)->toBeString();
                $scriptPatterns[] = '\p{' . $script . '}';
            }
            $scriptPattern = implode('', $scriptPatterns);
            if (preg_match('/(?![\p{Latin}\p{Common}\p{Inherited}' . $scriptPattern . '])\p{L}/u', $value, $match) === 1) {
                $problems[] = $term . ' [' . $locale . ']: has foreign script letter "' . $match[0] . '"';
            }
        }
    }

    expect($problems)->toBe([]);
});
