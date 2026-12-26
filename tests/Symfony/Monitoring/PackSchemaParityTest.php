<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\PackSchemaParity;

use Kadupul\Monitoring\Domain\PackValidator;
use Kadupul\Tests\Monitoring\JsonSchemaCheck;
use Kadupul\Tests\Monitoring\PackDocuments;
use Kadupul\Tests\Monitoring\PackValidatorFixture;

// PackValidator writes the schema's rules out by hand. This holds it to the
// schema itself: on every case in PackValidatorTest, jsonschema must reject
// what PHP rejects structurally, and accept what only the semantic rules reject.

const SEMANTIC_ONLY = [
    'duplicate metric id',
    'graph names an unknown metric',
    'alert names an unknown metric',
    'default interval below minimum',
    'preferred protocol nothing maps',
    'kadupul range excludes the running version',
    'kadupul range cannot be parsed',
];
/**
 * JSON Schema specifies ECMA-262 patterns, where $ matches only at the end.
 * Python's re, which jsonschema uses, also matches $ before a final
 * newline, so it accepts "openconfig-interfaces\n" as a pack name.
 * PackValidator follows ECMA-262 and rejects it.
 */
const PYTHON_IS_LENIENT = ['trailing newline is not accepted by an anchored pattern'];

beforeEach(function (): void {
    $reason = JsonSchemaCheck::skipReason();
    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }
});

test('the php validator and json schema agree on every case', function (): void {
    $names = [];
    $documents = [json_encode(PackDocuments::example(), JSON_THROW_ON_ERROR)];
    foreach (PackValidatorFixture::invalidDocuments() as $name => [$edit]) {
        $document = PackDocuments::example();
        $edit($document);
        $names[] = $name;
        $documents[] = json_encode($document, JSON_THROW_ON_ERROR);
    }
    $verdicts = JsonSchemaCheck::errors(PackDocuments::PACK_SCHEMA, $documents);

    expect($verdicts[0])->toBe([], 'The shipped example must satisfy its schema.');
    $validator = new PackValidator('1.2.35');
    foreach ($names as $i => $name) {
        $schemaErrors = $verdicts[$i + 1];
        expect($validator->validate(json_decode($documents[$i + 1], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)))->not->toBe([], $name);
        if (in_array($name, PYTHON_IS_LENIENT, true)) {
            expect($schemaErrors)->toBe([], $name . ': jsonschema now rejects this; move it out of PYTHON_IS_LENIENT.');
        } elseif (in_array($name, SEMANTIC_ONLY, true)) {
            expect($schemaErrors)->toBe([], $name . ' is a semantic rule; the schema alone must accept it.');
        } else {
            expect($schemaErrors)->not->toBe([], $name . ' was rejected by PackValidator but accepted by the schema.');
        }
    }
    expect(array_intersect(SEMANTIC_ONLY, $names))->toHaveCount(count(SEMANTIC_ONLY), 'A semantic case was renamed or removed.');
});
