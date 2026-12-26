<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FunctionsInventory;

use function Kadupul\Tools\FunctionsInventory\analyze_body;
use function Kadupul\Tools\FunctionsInventory\diff_against_disk;
use function Kadupul\Tools\FunctionsInventory\encode;
use function Kadupul\Tools\FunctionsInventory\find_declarations;
use function Kadupul\Tools\FunctionsInventory\generate;
use function Kadupul\Tools\FunctionsInventory\tokenize;
use function Kadupul\Tools\FunctionsInventory\tracked_php_files;
use function Kadupul\Tools\FunctionsInventory\validate_human;

require_once dirname(__DIR__, 2) . '/tools/functions-inventory.php';

beforeEach(function (): void {
    $this->scratch = '';
});

afterEach(function (): void {
    if ($this->scratch !== '') {
        exec('rm -rf ' . escapeshellarg($this->scratch));
    }
});

test('committed inventory matches lib functions', function (): void {
    $root = dirname(__DIR__, 2);
    $result = generate($root);

    expect($result['problems'])->toBe([])
        ->and(diff_against_disk($root, generate($root, true)['files']))->toBe([])
        ->and(count($result['records']))->toBeGreaterThan(200);
});

test('check command exits zero when current', function (): void {
    $root = dirname(__DIR__, 2);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/functions-inventory.php') . ' --check 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output))
        ->and(implode("\n", $output))->toContain('is current');
});

test('declarations cover references conditionals and methods', function (): void {
    $source = <<<'PHP'
<?php
/** Documented. */
function &by_reference(array &$rows, ?string $name = null, int|string ...$rest): ?array { return $rows; }
function plain($a, $b = ['x' => 1, 'y' => [2, 3]], $c = PHP_EOL) {
    $f = function ($z) { return $z; };
    $g = fn($z) => $z;
    function inner_named() {}
}
if (true) {
    function maybe($v) { return "{$v}"; }
}
class Holder { public function method() {} }
PHP;
    $found = [];
    foreach (find_declarations($source) as $declaration) {
        $found[$declaration['name']] = $declaration;
    }

    expect(array_keys($found))->toBe(['by_reference', 'plain', 'inner_named', 'maybe', 'method'])
        ->and($found['by_reference']['context'])->toBe('top')
        ->and($found['by_reference']['returns_reference'])->toBeTrue()
        ->and($found['by_reference']['docblock'])->toBeTrue()
        ->and($found['by_reference']['return_type'])->toBe('?array')
        ->and($found['plain']['docblock'])->toBeFalse()
        ->and($found['inner_named']['context'])->toBe('nested')
        ->and($found['maybe']['context'])->toBe('conditional');
    expect($found['method']['context'])->toBe('method')
        ->and($found['maybe']['end_line'])->toBe(10);

    [$rows, $name, $rest] = $found['by_reference']['parameters'];
    expect($rows['by_ref'])->toBeTrue()
        ->and($rows['type'])->toBe('array')
        ->and($name['nullable'])->toBeTrue()
        ->and($name['default'])->toBe('null')
        ->and($rest['variadic'])->toBeTrue()
        ->and($rest['type'])->toBe('int|string');

    expect($found['plain']['parameters'][1]['default'])->toBe("['x' => 1, 'y' => [2, 3]]")
        ->and($found['plain']['parameters'][2]['default'])->toBe('PHP_EOL');
});

test('body facts include unresolved hooks and session keys', function (): void {
    $source = <<<'PHP'
<?php
function sample($x) {
    global $config, $database_default;
    static $cache, $other;
    $_SESSION['sess_user_id'] = 1;
    $k = $_SESSION[$x];
    $r = $_REQUEST['a'] . $_SERVER['REQUEST_URI'];
    db_fetch_row_prepared('SELECT 1');
    db_execute('SELECT 2');
    db_execute('SELECT 3');
    header('X-Test: 1');
    echo 'out';
    $s = new static();
    api_plugin_hook('fixed_name');
    api_plugin_hook_function('dyn_' . $x, $y);
    fopen('f', 'r');
    exec('ls');
    helper();
    $o->helper();
    sample(1);
    exit;
}
function helper() {}
PHP;
    [$tokens, $lines] = tokenize($source);
    $declarations = find_declarations($source);
    $facts = analyze_body($tokens, $lines, $declarations[0], ['sample' => true, 'helper' => true]);

    expect($facts['uses_global'])->toBe(['config', 'database_default'])
        ->and($facts['static_variables'])->toBe(['cache', 'other'])
        ->and($facts['superglobals'])->toBe(['$_REQUEST', '$_SERVER', '$_SESSION'])
        ->and($facts['session']['keys'])->toBe(['(dynamic)', 'sess_user_id'])
        ->and($facts['db_calls'])->toBe(['db_execute' => 2, 'db_fetch_row_prepared' => 1])
        ->and($facts['headers'])->toBe(['header'])
        ->and($facts['exits'])->toBe(['exit'])
        ->and($facts['output'])->toBe(['echo']);
    expect($facts['file_functions'])->toBe(['fopen'])
        ->and($facts['process_functions'])->toBe(['exec'])
        ->and($facts['calls'])->toBe(['helper', 'sample']);

    $hooks = $facts['plugin_hooks'];
    expect($hooks[0]['name'])->toBe('fixed_name')
        ->and($hooks[0]['resolved'])->toBeTrue()
        ->and($hooks[1]['name'])->toBeNull()
        ->and($hooks[1]['resolved'])->toBeFalse()
        ->and($hooks[1]['expression'])->toBe("'dyn_' . \$x");
});

test('regeneration keeps human fields and refuses unlisted functions', function (): void {
    $root = temporaryRepository();
    $path = $root . '/docs/migration/functions-inventory/title_trim.json';
    $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $record['human']['status'] = 'planned';
    $record['human']['notes'] = 'kept by hand';
    $record['static']['start_line'] = 999;
    file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    $result = generate($root);

    expect($result['problems'])->toBe([]);
    $regenerated = json_decode($result['files']['docs/migration/functions-inventory/title_trim.json'], true, 512, JSON_THROW_ON_ERROR);
    expect($regenerated['human']['status'])->toBe('planned')
        ->and($regenerated['human']['notes'])->toBe('kept by hand')
        ->and($regenerated['static']['start_line'])->not->toBe(999)
        ->and(diff_against_disk($root, $result['files']))->not->toBe([], 'stale static facts must be reported');

    file_put_contents($root . '/lib/functions.php', "\nfunction brand_new_function() {}\n", FILE_APPEND);
    expect(generate($root)['new_functions'])->toBe(['brand_new_function']);
});

test('check reports removed function as orphan', function (): void {
    $root = temporaryRepository();
    $source = (string) file_get_contents($root . '/lib/functions.php');
    $source = preg_replace('/^function padleft\(.*?^}\n/ms', '', $source, 1, $count);
    expect($count)->toBe(1);
    file_put_contents($root . '/lib/functions.php', $source);

    $messages = diff_against_disk($root, generate($root)['files']);

    expect($messages)->toContain('orphan: docs/migration/functions-inventory/padleft.json (function no longer declared in lib/functions.php)');
});

test('status gate requires behavior record', function (): void {
    $root = scratchDirectory();
    $golden = 'tests/Golden/functions/kadupul/php-8.4';
    mkdir($root . '/' . $golden, 0775, true);
    file_put_contents($root . '/' . $golden . '/title_trim.json', json_encode(['function' => 'title_trim', 'cases' => []]));
    file_put_contents($root . '/' . $golden . '/padleft.json', json_encode(['function' => 'padleft', 'cases' => []]));
    file_put_contents($root . '/' . $golden . '/nameless.json', json_encode(['cases' => []]));
    file_put_contents($root . '/' . $golden . '/broken.json', '{not json');
    file_put_contents($root . '/composer.json', '{}');
    $human = [
        'target_module' => 'Platform/Domain/Text',
        'wave' => 1,
        'status' => 'implemented',
        'lts_status' => 'not assessed',
        'behavior_record' => null,
        'notes' => '',
    ];

    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('requires a behavior_record');

    $human['behavior_record'] = 'tests/Golden/functions/does_not_exist.json';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('is not a file in the repository');

    $human['behavior_record'] = 'composer.json';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('must be under tests/Golden/functions/');

    $human['behavior_record'] = $golden . '/padleft.json';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('records function "padleft", not title_trim');

    $human['behavior_record'] = $golden . '/nameless.json';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('records function "(none)"');

    $human['behavior_record'] = $golden . '/broken.json';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('is not valid JSON');

    $human['behavior_record'] = $golden . '/title_trim.json';
    expect(validate_human($root, 'title_trim', $human))->toBe([]);

    $human['behavior_record'] = '../outside.json';
    expect(validate_human($root, 'title_trim', $human))->not->toBe([]);

    $human['status'] = 'done';
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('is not one of');

    $human['status'] = 'verified';
    $human['behavior_record'] = null;
    expect(implode("\n", validate_human($root, 'title_trim', $human)))->toContain('requires a behavior_record');
});

test('check ignores fan out from unrelated files', function (): void {
    $root = temporaryRepository();
    mkdir($root . '/src');
    file_put_contents($root . '/src/x.php', "<?php\n\$mailer = 1;\nget_item();\n");
    exec('git -C ' . escapeshellarg($root) . ' add -A 2>&1', $output, $status);
    expect($status)->toBe(0, implode("\n", $output));

    expect(diff_against_disk($root, generate($root, true)['files']))->toBe([]);

    $refreshed = diff_against_disk($root, generate($root)['files']);
    expect(implode("\n", $refreshed))->toInclude('stale: docs/migration/functions-inventory/mailer.json', 'plain generation must still refresh fan_out');
});

test('check still reports changed signature', function (): void {
    $root = temporaryRepository();
    $source = (string) file_get_contents($root . '/lib/functions.php');
    $changed = preg_replace('/^function padleft\(/m', 'function padleft($extra, ', $source, 1, $count);
    expect($count)->toBe(1);
    file_put_contents($root . '/lib/functions.php', $changed);

    $messages = implode("\n", diff_against_disk($root, generate($root, true)['files']));

    expect($messages)->toContain('stale: docs/migration/functions-inventory/padleft.json');
});

test('tracked php files matches git and skips untracked files', function (): void {
    $root = scratchDirectory();
    mkdir($root . '/dir with space');
    foreach (['a.php', 'dir with space/b.php', "it's.php", 'notes.txt'] as $path) {
        file_put_contents($root . '/' . $path, "<?php\n");
    }
    exec('git -C ' . escapeshellarg($root) . ' init -q 2>&1 && git -C ' . escapeshellarg($root) . ' add -A 2>&1', $output, $status);
    expect($status)->toBe(0, implode("\n", $output));
    file_put_contents($root . '/untracked.php', "<?php\n");

    $listed = (string) shell_exec('git -C ' . escapeshellarg($root) . " ls-files -z -- '*.php'");
    $expected = array_values(array_filter(explode("\0", $listed), static fn(string $f): bool => $f !== ''));
    sort($expected, SORT_STRING);

    expect(tracked_php_files($root))->toBe(['a.php', 'dir with space/b.php', "it's.php"])
        ->and(tracked_php_files($root))->toBe($expected);
});

test('tracked php files throws outside a git checkout', function (): void {
    $root = scratchDirectory();
    file_put_contents($root . '/a.php', "<?php\n");
    // Stop git from discovering a repository above the scratch directory.
    $ceiling = getenv('GIT_CEILING_DIRECTORIES');
    putenv('GIT_CEILING_DIRECTORIES=' . dirname($root));

    try {
        tracked_php_files($root);
        $this->fail('tracked_php_files() must reject a directory that is not a git checkout');
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toContain('git ls-files failed (exit 128); run the inventory from a git checkout');
    } finally {
        putenv($ceiling === false ? 'GIT_CEILING_DIRECTORIES' : 'GIT_CEILING_DIRECTORIES=' . $ceiling);
    }
});

test('encode keeps containers on one line up to one hundred columns', function (): void {
    foreach ([95, 96] as $length) {
        $line = '["' . str_repeat('x', $length) . '"]';

        expect(encode([str_repeat('x', $length)]))->toBe($line . "\n");
    }
    expect(strlen(trim(encode([str_repeat('x', 96)]))))->toBe(100)
        ->and(encode([str_repeat('x', 97)]))->toBe("[\n    \"" . str_repeat('x', 97) . "\"\n]\n");
});

test('encode counts indentation key and trailing comma', function (): void {
    // The inner list sits at 4 spaces + '"key": ' and is followed by a comma, so 84 characters reach column 100.
    foreach ([83 => true, 84 => true, 85 => false] as $length => $inline) {
        $lines = explode("\n", encode(['key' => [str_repeat('x', $length)], 'z' => 1]));

        if ($inline) {
            expect($lines[1])->toBe('    "key": ["' . str_repeat('x', $length) . '"],')
                ->and(strlen($lines[1]))->toBeLessThanOrEqual(100);
        } else {
            expect($lines[1])->toBe('    "key": [')
                ->and($lines[2])->toBe('        "' . str_repeat('x', $length) . '"');
        }
    }
});

test('encode empty containers and unicode width', function (): void {
    expect(encode([]))->toBe("[]\n")
        ->and(encode(['e' => [], 'o' => new \stdClass(), 'p' => str_repeat('x', 100)]))->toBe("{\n    \"e\": [],\n    \"o\": {},\n    \"p\": \"" . str_repeat('x', 100) . "\"\n}\n");
    // Columns are characters, not bytes: 96 two-byte characters still fit.
    expect(encode([str_repeat('é', 96)]))->toBe('["' . str_repeat('é', 96) . "\"]\n")
        ->and(encode([str_repeat('é', 97)]))->toBe("[\n    \"" . str_repeat('é', 97) . "\"\n]\n");
});

test('encode round trips awkward values', function (): void {
    $values = [
        'quote' => 'say "hi"', 'backslash' => 'a\\b', 'slash' => 'a/b', 'brace' => '{[}]', 'comma' => 'a, b: c',
        'control' => "tab\there\nnewline\x01", 'unicode' => "é \u{1F600} \u{2028}", 'empty' => '', 'zero' => '0',
        'ints' => [0, -1, PHP_INT_MAX], 'floats' => [0.0, 1.0, 0.5, -2.25e-10], 'bools' => [true, false, null],
        'nested' => ['a' => [], 'b' => [[], [[]]], 'c' => ['d' => ['e' => str_repeat('long ', 30)]]],
        'objects' => [['k' => 1], ['k' => [1, 2, 3], 'long' => str_repeat('y', 90)]],
        'key"with\\odd/keys' => 1,
    ];
    $encoded = encode($values);

    expect(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR))->toBe($values)
        ->and($encoded)->toEndWith("}\n")
        ->and(encode(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR)))->toBe($encoded)
        ->and($encoded)->toContain('"floats": [0.0, 1.0, 0.5, -2.25e-10]')
        ->toContain('é')
        ->toContain('a/b');
});

function scratchDirectory(): string
{
    test()->scratch = sys_get_temp_dir() . '/functions-inventory-' . bin2hex(random_bytes(6));
    mkdir(test()->scratch, 0775, true);

    return test()->scratch;
}

/**
 * A git repository holding only the files the generator reads, so the
 * test never touches the working tree it runs from.
 */
function temporaryRepository(): string
{
    $root = dirname(__DIR__, 2);
    scratchDirectory();
    mkdir(test()->scratch . '/lib', 0775, true);
    mkdir(test()->scratch . '/docs/migration', 0775, true);
    copy($root . '/lib/functions.php', test()->scratch . '/lib/functions.php');
    exec('cp -R ' . escapeshellarg($root . '/docs/migration/functions-inventory') . ' ' . escapeshellarg(test()->scratch . '/docs/migration/'));
    // Records name their golden as behavior_record, and the generator wants that file tracked.
    mkdir(test()->scratch . '/tests/Golden', 0775, true);
    exec('cp -R ' . escapeshellarg($root . '/tests/Golden/functions') . ' ' . escapeshellarg(test()->scratch . '/tests/Golden/'));
    exec('git -C ' . escapeshellarg(test()->scratch) . ' init -q && git -C ' . escapeshellarg(test()->scratch) . ' add -A 2>&1', $output, $status);
    expect($status)->toBe(0, implode("\n", $output));

    return test()->scratch;
}
