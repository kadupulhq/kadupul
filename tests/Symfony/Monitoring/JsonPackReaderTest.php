<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\JsonPackReader;

use Kadupul\Monitoring\Domain\InvalidPack;
use Kadupul\Monitoring\Domain\PackValidator;
use Kadupul\Monitoring\Infrastructure\Pack\JsonPackReader;
use Kadupul\Monitoring\Infrastructure\Pack\PackDirectoryUnreadable;
use Kadupul\Tests\Monitoring\PackDocuments;

beforeEach(function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-packs-' . bin2hex(random_bytes(6));
    mkdir($directory);
    // The reader reports resolved paths; on macOS the temporary directory is behind a symlink.
    $this->directory = (string) realpath($directory);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

test('the shipped example directory yields the example pack', function (): void {
    $documents = (new JsonPackReader())->readDirectory(dirname(PackDocuments::EXAMPLE));

    $path = realpath(PackDocuments::EXAMPLE);
    expect(array_keys($documents))->toBe([$path]);
    $pack = (new PackValidator('1.2.35'))->parse($documents[$path], $path);
    expect($pack->name)->toBe('openconfig-interfaces');
});

test('only pack files are read in name order', function (): void {
    write('b.pack.json', '{"name": "b"}');
    write('a.pack.json', '{"name": "a"}');
    write('a.pack.yaml', 'name: a');
    write('notes.json', '{}');

    $documents = (new JsonPackReader())->readDirectory($this->directory);

    expect(array_keys($documents))->toBe([$this->directory . '/a.pack.json', $this->directory . '/b.pack.json'])
        ->and($documents[$this->directory . '/a.pack.json'])->toBeInstanceOf(\stdClass::class);
});

test('empty objects and arrays stay distinct', function (): void {
    write('p.pack.json', '{"capabilities": {}, "metrics": []}');

    $document = (new JsonPackReader())->readFile($this->directory . '/p.pack.json');

    expect($document->capabilities)->toBeInstanceOf(\stdClass::class)
        ->and($document->metrics)->toBe([]);
});

test('integers beyond php int max are not turned into floats', function (): void {
    write('p.pack.json', '{"collection": {"interval_seconds": {"min": 18446744073709551616}}}');

    $document = (new JsonPackReader())->readFile($this->directory . '/p.pack.json');

    expect($document->collection->interval_seconds->min)->toBe('18446744073709551616');
});

test('malformed json fails with the file named', function (): void {
    write('broken.pack.json', '{"name": "x",}');

    expect(fn() => (new JsonPackReader())->readDirectory($this->directory))->toThrow(function (InvalidPack $e): void {
        expect($e->source)->toBe($this->directory . '/broken.pack.json')
            ->and($e->getMessage())->toContain('not valid JSON');
    }, message: 'Malformed JSON was accepted.');
});

test('a missing directory is reported', function (): void {
    $this->expectException(PackDirectoryUnreadable::class);
    $this->expectExceptionMessage($this->directory . '/missing');

    (new JsonPackReader())->readDirectory($this->directory . '/missing');
});

function write(string $name, string $content): void
{
    file_put_contents(test()->directory . '/' . $name, $content);
}
