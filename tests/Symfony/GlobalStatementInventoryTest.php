<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GlobalStatementInventory;

use function Kadupul\Tests\Security\GlobalStatements\compare;
use function Kadupul\Tests\Security\GlobalStatements\compare_with_base;
use function Kadupul\Tests\Security\GlobalStatements\count_source;
use function Kadupul\Tests\Security\GlobalStatements\parse_baseline;

require_once dirname(__DIR__) . '/security/global_statement_inventory.php';

// The global statement ratchet in tests/security may only tighten. These cases
// pin what the counter reads as a statement and run the check as CI runs it.

beforeEach(function (): void {
    $this->scratch = '';
});

afterEach(function (): void {
    if ($this->scratch !== '') {
        exec('rm -rf ' . escapeshellarg($this->scratch));
    }
});

dataset('fixtures', function (): iterable {
    yield 'one, several and multi-line statements in functions' => ['function-scope.php', 4, 6];
    yield 'comments, strings, heredocs, $GLOBALS and members named global' => ['not-statements.php', 0, 0];
    yield 'file scope, nested function, static closure and anonymous class' => ['nested-scopes.php', 4, 5];
    yield 'variable variables, braced names with commas and a close tag' => ['variable-names.php', 2, 3];
});

test('counts statements and variables', function (string $fixture, int $statements, int $variables): void {
    $source = (string) file_get_contents(dirname(__DIR__) . '/Fixtures/global-statements/' . $fixture);

    expect(count_source($source))->toBe(['statements' => $statements, 'variables' => $variables]);
})->with('fixtures');

test('unparsable source fails instead of counting zero', function (): void {
    $this->expectException(\ParseError::class);

    count_source("<?php\nfunction broken( {\n    global \$config;\n");
});

test('repository matches its baseline', function (): void {
    [$status, $output] = check(dirname(__DIR__, 2));

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith('OK: ');
});

test('check passes at the baseline and fails above it', function (): void {
    $root = repository(['lib/a.php' => "<?php\nfunction a() {\n    global \$config;\n}\n"]);
    writeBaseline($root);

    [$status, $output] = check($root);
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK: 1 global statements naming 1 variables in 1 files');

    file_put_contents($root . '/lib/a.php', "<?php\nfunction a() {\n    global \$config, \$item_rows;\n}\n");
    [$status, $output] = check($root);
    expect($status)->toBe(1, $output)
        ->and($output)->toContain('lib/a.php: 1 -> 1 statements, 1 -> 2 variables');

    file_put_contents($root . '/lib/b.php', "<?php\nglobal \$config;\n");
    [$status, $output] = check($root);
    expect($status)->toBe(1, $output)
        ->and($output)->toContain('lib/b.php: 0 -> 1 statements, 0 -> 1 variables');
});

test('check names the refresh command when the count falls', function (): void {
    $root = repository(['lib/a.php' => "<?php\nfunction a() {\n    global \$config;\n    global \$item_rows;\n}\n"]);
    writeBaseline($root);
    file_put_contents($root . '/lib/a.php', "<?php\nfunction a() {\n    global \$config;\n}\n");

    [$status, $output] = check($root);
    expect($status)->toBe(1, $output)
        ->and($output)->toContain('lib/a.php: 2 -> 1 statements, 2 -> 1 variables')
        ->toContain('php tests/security/global_statement_inventory.php > tests/security/baselines/global_statements.baseline.tsv');

    writeBaseline($root);
    [$status, $output] = check($root);
    expect($status)->toBe(0, $output);
});

test('new source file under src is rejected even with a raised baseline', function (): void {
    $root = repository(['src/Old.php' => "<?php\nfunction old() {\n    global \$config;\n}\n"]);
    writeBaseline($root);
    git($root, 'add -A');
    git($root, 'commit -q -m base');

    file_put_contents($root . '/src/New.php', "<?php\nfunction fresh() {\n    global \$config;\n}\n");
    [$status, $output] = check($root);
    expect($status)->toBe(1, $output)
        ->and($output)->toContain('src/New.php: 0 -> 1 statements, 0 -> 1 variables (a new file under src/ may not use global)');

    writeBaseline($root);
    [$status, $output] = check($root, 'HEAD');
    expect($status)->toBe(1, $output)
        ->and($output)->toContain('baseline adds src/New.php')
        ->toContain('baseline statements rose from 1 to 2');
});

test('base comparison allows a rename outside src', function (): void {
    $base = parse_baseline("file\tstatements\tvariables\nlib/old.php\t2\t3\nsrc/A.php\t1\t1\n");
    $moved = parse_baseline("file\tstatements\tvariables\nlib/new.php\t2\t3\nsrc/A.php\t1\t1\n");
    $lowered = parse_baseline("file\tstatements\tvariables\nlib/new.php\t1\t1\n");

    expect(compare_with_base($base, $moved))->toBe([])
        ->and(compare_with_base($base, $lowered))->toBe([])
        ->and(compare($moved, $moved))->toBe(['rises' => [], 'falls' => []]);
});

test('excluded trees are not counted', function (): void {
    $global = "<?php\nglobal \$config;\n";
    $root = repository([
        'lib/a.php' => $global,
        'include/vendor/package/a.php' => $global,
        'vendor/package/a.php' => $global,
        'tests/Unit/a.php' => $global,
        'var/cache/a.php' => $global,
    ]);
    file_put_contents($root . '/.gitignore', "var/\n");

    [$status, $output] = invoke($root, []);
    expect($status)->toBe(0, $output)
        ->and($output)->toBe("file\tstatements\tvariables\nlib/a.php\t1\t1\n");
});

test('malformed baseline is an error', function (): void {
    $this->expectException(\RuntimeException::class);

    parse_baseline("file\tstatements\tvariables\nlib/a.php\t0\t0\n");
});

/**
 * @param array<string, string> $files
 */
function repository(array $files): string
{
    test()->scratch = sys_get_temp_dir() . '/global-statements-' . bin2hex(random_bytes(6));
    mkdir(test()->scratch . '/tests/security/baselines', 0775, true);
    copy(dirname(__DIR__) . '/security/global_statement_inventory.php', test()->scratch . '/tests/security/global_statement_inventory.php');
    foreach ($files as $path => $source) {
        if (!is_dir(dirname(test()->scratch . '/' . $path))) {
            mkdir(dirname(test()->scratch . '/' . $path), 0775, true);
        }
        file_put_contents(test()->scratch . '/' . $path, $source);
    }
    git(test()->scratch, 'init -q');
    git(test()->scratch, 'config user.email test@example.invalid');
    git(test()->scratch, 'config user.name test');
    git(test()->scratch, 'config commit.gpgsign false');

    return test()->scratch;
}

function writeBaseline(string $root): void
{
    [$status, $output] = invoke($root, []);
    expect($status)->toBe(0, $output);
    file_put_contents($root . '/tests/security/baselines/global_statements.baseline.tsv', $output);
}

/**
 * @return array{int, string}
 */
function check(string $root, ?string $base = null): array
{
    return invoke($root, $base === null ? ['--check'] : ['--check', '--base', $base]);
}

/**
 * @param list<string> $args
 * @return array{int, string}
 */
function invoke(string $root, array $args): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/security/global_statement_inventory.php');
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }
    exec($command . ' 2>&1', $lines, $status);

    return [$status, implode("\n", $lines) . "\n"];
}

function git(string $root, string $args): void
{
    exec('git -C ' . escapeshellarg($root) . ' ' . $args . ' 2>&1', $lines, $status);
    expect($status)->toBe(0, implode("\n", $lines));
}
