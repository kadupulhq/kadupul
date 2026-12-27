<?php
// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

test('template CLI distinguishes failed imports from successful previews and imports', function ($scenario, $status, $expected) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/template-cli-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        foreach (['cli', 'lib', 'include'] as $folder) {
            mkdir($dir . '/' . $folder, 0700);
        }
        copy($root . '/cli/import_template.php', $dir . '/cli/import_template.php');
        copy($root . '/lib/xml.php', $dir . '/lib/xml.php');
        foreach (['poller', 'utility'] as $file) {
            file_put_contents($dir . '/lib/' . $file . '.php', '<?php');
        }
        file_put_contents($dir . '/include/cli_check.php', <<<'PHP'
<?php
$config = ['base_path' => dirname(__DIR__), 'library_path' => dirname(__DIR__) . '/lib', 'poller_id' => 1, 'is_web' => false];
$messages = [7 => ['message' => 'XML parse error.']];
$hash_type_names = ['host_template' => 'Device Templates'];
define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_HIGH', 4);
define('CACTI_VERSION', '1.2.33');
$hash_type_codes = ['data_input_method' => '03', 'vdef' => '18'];
$cacti_version_codes = [CACTI_VERSION => '0101'];
function cacti_version_compare($a, $b, $operator) { return version_compare($a, $b, $operator); }
function db_fetch_assoc($sql) { return []; }
function db_begin_transaction() { return true; }
function db_commit_transaction() {
    static $commits = 0;
    if (++$commits === 2 && getenv('IMPORT_CASE') === 'commit-failure') {
        return false;
    }
    echo "COMMIT\n";
    return true;
}
function db_rollback_transaction() { echo "ROLLBACK\n"; return true; }
function xml_detect_ignorable_hash_cache($hash, $row) { return false; }
function xml_to_data_input_method($hash, &$row, &$cache, $allowed, &$refused) {
    if ($row['name'] === 'Rolled back' && getenv('IMPORT_CASE') === 'rollback') {
        return false;
    }
    $GLOBALS['import_debug_info'] = ['title' => $row['name'], 'type' => 'new', 'result' => 'success'];
    return [];
}
function db_fetch_cell_prepared($sql, $params = []) { return str_contains($sql, 'FROM vdef') ? 0 : 1; }
function preset_vdef_form_list() { return []; }
function compare_data($save, $previous, $type) { return 0; }
function sql_save($save, $table) { return 1; }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function cacti_count($value) { return count($value); }
function cacti_log(...$args) {}
function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }
function html_escape($text) { return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function html_start_box($title, ...$options) { print '<table><tr><th>' . $title . '</th></tr>'; }
function html_end_box() { print '</table>'; }
PHP);
        $source = file_get_contents($root . '/lib/import.php');
        $library = '<?php ' . test_php_function_source($source, 'import_display_results');
        $xml = match ($scenario) {
            'commit-failure', 'rollback' => '<cacti><hash_03aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa><name>Saved</name></hash_03aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa>'
                . '<hash_03bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb><name>Rolled back</name></hash_03bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb></cacti>',
            'nested' => '<cacti><hash_18aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa><items><bad_hash><value>1</value></bad_hash></items></hash_18aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa></cacti>',
            'unclosed' => '<cacti>',
            'empty' => '',
            'invalid' => '<cacti><bad_hash><name>Invalid</name></bad_hash></cacti>',
            'trailing' => '<cacti><hash_0000010123456789abcdef0123456789abcdef><name>Fixture</name></hash_0000010123456789abcdef0123456789abcdef></cacti>junk',
            default => null,
        };
        if ($xml !== null) {
            foreach (['import_xml_data', 'import_data_input_realm_allowed', 'parse_xml_hash', 'check_hash_type', 'check_hash_version', 'xml_to_vdef', 'import_xml_refused_reference'] as $function) {
                $library .= test_php_function_source($source, $function);
            }
        } else {
            $library .= <<<'PHP'
function import_xml_data(&$xml, ...$options) {
    $scenario = getenv('IMPORT_CASE');
    if ($scenario === 'rejected') {
        return false;
    }
    $row = ['title' => 'Fixture device', 'type' => $scenario === 'unchanged' ? 'unchanged' : 'updated',
        'result' => $GLOBALS['preview_only'] ? 'preview' : 'success'];
    $rows = [$row];
    if ($scenario === 'partial') {
        $rows[] = ['title' => 'Rejected template', 'type' => 'new', 'result' => 'fail'];
    }
    return ['host_template' => $rows, 'files' => ['fixture.xml' => 'unchanged']];
}
PHP;
        }
        file_put_contents($dir . '/lib/import.php', $library);
        file_put_contents($dir . '/template.xml', $xml ?? '<cacti/>');
        $command = [PHP_BINARY, '-d', 'display_errors=stderr', 'cli/import_template.php', '--filename=' . $dir . '/template.xml'];
        if ($scenario === 'preview' || $scenario === 'rejected') {
            $command[] = '--preview';
        }
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $dir . '/stdout', 'w'],
            2 => ['file', $dir . '/stderr', 'w'],
        ], $pipes, $dir, ['IMPORT_CASE' => $scenario] + getenv());
        expect(is_resource($process))->toBeTrue();
        $code = proc_close($process);
        $errors = file_get_contents($dir . '/stderr');
        $output = file_get_contents($dir . '/stdout');
        expect($errors . $output)->not->toContain('Warning:', 'Fatal error:', '<table', '<span');
        expect($code)->toBe($status);
        expect($status ? $errors : $output)->toContain($expected);
        if ($status === 0) {
            expect($errors)->toBe('');
        }
        if ($scenario === 'commit-failure') {
            expect($output)->toContain('[success] Saved')->not->toContain('[success] Rolled back');
        }
        if ($scenario === 'rollback') {
            expect($output)->toContain("COMMIT\nROLLBACK", '[success] Saved')->not->toContain('[success] Rolled back');
        }
        if ($scenario === 'partial') {
            expect($output)->toContain('[success]', 'Fixture device', '[fail]', 'Rejected template');
        }
    } finally {
        $files = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
})->with([
    ['nested', 1, 'XML parse error.'],
    ['unclosed', 1, 'XML parse error.'],
    ['empty', 1, 'XML parse error.'],
    ['invalid', 1, 'XML parse error.'],
    ['trailing', 1, 'XML parse error.'],
    ['rejected', 1, 'ERROR: Template import or preview failed'],
    ['commit-failure', 1, 'ERROR: Template import or preview failed'],
    ['rollback', 1, 'ERROR: Template import or preview failed'],
    ['partial', 1, 'ERROR: Template import or preview failed'],
    ['preview', 0, 'would make the following changes'],
    ['import', 0, 'has imported the following items'],
    ['unchanged', 0, '[unchanged]'],
]);
