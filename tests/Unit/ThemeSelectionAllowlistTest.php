<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Unit\ThemeSelectionAllowlist;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

/*
 * Runs the real get_selected_theme() and cacti_validate_theme() from
 * lib/functions.php in a child process. Other test files load or stub
 * lib/functions.php, and cacti_validate_theme() caches its allowlist in a
 * static, so each case needs a fresh interpreter.
 */

beforeEach(function (): void {
    $this->root = '';
    $this->root = sys_get_temp_dir() . '/kadupul-theme-allowlist-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/include/themes', 0700, true);
});

afterEach(function (): void {
    removeTree($this->root);
});

test('installed session theme is returned without touching the database', function (): void {
    installTheme('dark', true);
    installTheme('modern', true);

    $state = selectTheme(
        array('dark' => 'Dark', 'modern' => 'Modern'),
        array('selected_theme' => 'dark', 'sess_user_id' => 7),
        'modern',
        'modern'
    );

    expect($state['theme'])->toBe('dark')
        ->and($state['updates'])->toBe(array())
        ->and($state['lookups'])->toBe(0);
});

test('installed user theme is returned and cached in the session', function (): void {
    installTheme('dark', true);
    installTheme('modern', true);

    $state = selectTheme(
        array('dark' => 'Dark', 'modern' => 'Modern'),
        array('sess_user_id' => 7),
        'modern',
        'dark'
    );

    expect($state['theme'])->toBe('dark')
        ->and($state['session']['selected_theme'])->toBe('dark')
        ->and($state['updates'])->toBe(array());
});

test('stored theme outside the installed list falls back and repairs the user row', function (): void {
    installTheme('classic', true);
    installTheme('modern', true);
    // A main.css outside include/themes is what made the old file_exists
    // check accept a traversal value.
    mkdir($this->root . '/evil', 0700);
    file_put_contents($this->root . '/evil/main.css', '');

    $state = selectTheme(
        array('classic' => 'Classic', 'modern' => 'Modern'),
        array('sess_user_id' => 7),
        'modern',
        '../../evil'
    );

    expect($state['theme'])->toBe('modern')
        ->and($state['session']['selected_theme'])->toBe('modern')
        ->and($state['updates'])->toBe(array(array('modern', 7)));
});

test('non classic fallback repairs the user once and caches the result', function (): void {
    foreach (array('classic', 'dark', 'modern') as $theme) {
        installTheme($theme, true);
    }
    $state = selectTheme(array('classic' => 'Classic', 'dark' => 'Dark', 'modern' => 'Modern'), array('sess_user_id' => 7), 'modern', '../invalid');
    expect($state['theme'])->toBe('dark')
        ->and($state['again'])->toBe('dark')
        ->and($state['session']['selected_theme'])->toBe('dark')
        ->and($state['updates'])->toBe(array(array('dark', 7)))
        ->and($state['lookups'])->toBe(1);
});

test('classic is used when all non classic stylesheets are missing', function (): void {
    installTheme('classic', true);
    installTheme('dark', false);
    installTheme('modern', false);
    $state = selectTheme(array('classic' => 'Classic', 'dark' => 'Dark', 'modern' => 'Modern'), array('sess_user_id' => 7), 'modern', 'dark');
    expect($state['theme'])->toBe('classic')
        ->and($state['again'])->toBe('classic')
        ->and($state['updates'])->toBe(array(array('classic', 7)))
        ->and($state['lookups'])->toBe(1);
});

test('session theme outside the installed list is ignored', function (): void {
    installTheme('modern', true);
    mkdir($this->root . '/evil', 0700);
    file_put_contents($this->root . '/evil/main.css', '');

    foreach (array('../../evil', array('modern'), 'Modern') as $requested) {
        $state = selectTheme(
            array('modern' => 'Modern'),
            array('selected_theme' => $requested),
            'modern',
            ''
        );

        expect($state['theme'])->toBe('modern')
            ->and($state['session']['selected_theme'])->toBe('modern')
            ->and($state['updates'])->toBe(array());
    }
});

test('installed theme without a stylesheet is skipped', function (): void {
    installTheme('classic', false);
    installTheme('paw', true);

    $state = selectTheme(
        array('classic' => 'Classic', 'paw' => 'Paw'),
        array('sess_user_id' => 3),
        'classic',
        ''
    );

    expect($state['theme'])->toBe('paw')
        ->and($state['updates'])->toBe(array(array('paw', 3)));
});

test('fallback without a logged in user writes nothing', function (): void {
    installTheme('modern', true);

    $state = selectTheme(array('modern' => 'Modern'), array(), 'invalid/theme', '');

    expect($state['theme'])->toBe('modern')
        ->and($state['updates'])->toBe(array());
});

test('no usable theme falls back to a fixed name', function (): void {
    $withClassic = selectTheme(array('classic' => 'Classic', 'dark' => 'Dark'), array(), '../x', '');
    expect($withClassic['theme'])->toBe('classic');

    $withoutClassic = selectTheme(array('dark' => 'Dark'), array(), '../x', '');
    expect($withoutClassic['theme'])->toBe('dark');

    $empty = selectTheme(array(), array(), '../x', '');
    expect($empty['theme'])->toBe('modern');
});

test('valid requested graph theme is returned', function (): void {
    installTheme('modern', true);
    installTheme('dark', true);

    expect(validateTheme('dark', 'modern'))->toBe('dark')
        ->and(validateTheme('../modern', 'dark'))->toBe('modern');
});

test('configured default is used when it is installed', function (): void {
    installTheme('modern', true);
    installTheme('dark', true);

    expect(validateTheme('../../etc/passwd', 'dark'))->toBe('dark');
});

test('configured default outside the installed list is replaced', function (): void {
    installTheme('modern', true);
    installTheme('dark', true);
    mkdir($this->root . '/evil', 0700);
    file_put_contents($this->root . '/evil/rrdtheme.php', '<?php');

    expect(validateTheme('attacker', '../../evil'))->toBe('modern')
        ->and(validateTheme('attacker', 'evil'))->toBe('modern')
        ->and(validateTheme('attacker', ''))->toBe('modern');
});

test('invalid default without modern uses the first installed theme', function (): void {
    installTheme('sunrise', true);
    installTheme('dark', true);

    expect(validateTheme('attacker', 'invalid/default'))->toBe('dark');
});

test('invalid default with no installed theme uses modern', function (): void {
    expect(validateTheme('attacker', 'invalid/default'))->toBe('modern');
});

function installTheme(string $name, bool $withStylesheet): void
{
    $directory = test()->root . '/include/themes/' . $name;
    mkdir($directory, 0700);
    file_put_contents($directory . '/rrdtheme.php', '<?php');

    if ($withStylesheet) {
        file_put_contents($directory . '/main.css', '');
    }
}

/**
 * @param array<string, string> $themes
 * @param array<string, mixed>  $session
 *
 * @return array{theme: mixed, session: array<string, mixed>, updates: list<array<int, mixed>>, lookups: int}
 */
function selectTheme(array $themes, array $session, string $configured, string $userTheme): array
{
    $script = stubs($configured)
        . 'function db_table_exists($table) { return true; }'
        . 'function db_fetch_cell_prepared($query, $params) { $GLOBALS["lookups"]++; return ' . var_export($userTheme, true) . '; }'
        . 'function db_execute_prepared($query, $params) { $GLOBALS["updates"][] = $params; return true; }'
        . loadFunctions()
        . '$GLOBALS["themes"] = ' . var_export($themes, true) . ';'
        . '$GLOBALS["updates"] = array();'
        . '$GLOBALS["lookups"] = 0;'
        . '$_SESSION = ' . var_export($session, true) . ';'
        . '$theme = get_selected_theme(); $again = get_selected_theme();'
        . 'echo json_encode(array("theme" => $theme, "again" => $again, "session" => $_SESSION, "updates" => $GLOBALS["updates"], "lookups" => $GLOBALS["lookups"]), JSON_THROW_ON_ERROR);';

    return json_decode(runPhp($script), true, flags: JSON_THROW_ON_ERROR);
}

function validateTheme(string $requested, string $configured): string
{
    $script = stubs($configured)
        . loadFunctions()
        . 'echo cacti_validate_theme(' . var_export($requested, true) . ');';

    return runPhp($script);
}

function stubs(string $configured): string
{
    return '$GLOBALS["config"] = array("base_path" => ' . var_export(test()->root, true)
        . ', "is_web" => false, "config_options_array" => array("selected_theme" => '
        . var_export($configured, true) . ', "default_graph_theme" => ' . var_export($configured, true) . '));';
}

function loadFunctions(): string
{
    return 'require_once ' . var_export(dirname(__DIR__, 2) . '/lib/functions.php', true) . ';';
}

function runPhp(string $script): string
{
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    if ($coverage !== null) {
        $script = 'define("THEME_SELECTION_TEST_COVERAGE", true); define("RRD_TEST_COVERAGE_DIRECTORY", '
            . var_export(test()->root, true) . '); $vendorErrorLevel = error_reporting(); error_reporting($vendorErrorLevel & ~E_DEPRECATED); require '
            . var_export(dirname(__DIR__) . '/Fixtures/rrd-process-coverage.php', true) . '; error_reporting($vendorErrorLevel);' . $script;
    }
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'auto_prepend_file=', '-d', 'pcov.directory=/', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r', $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );

    expect($process)->toBeResource();

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, $error)
        ->and($error)->toBe('')
        ->and($output)->toBeString();

    if ($coverage !== null) {
        $reports = glob(test()->root . '/*.coverage');
        expect($reports)->toHaveCount(1);
        foreach ($reports as $report) {
            $coverage->merge(unserialize(file_get_contents($report)));
            unlink($report);
        }
    }
    return $output;
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        if (file_exists($path)) {
            unlink($path);
        }

        return;
    }

    foreach (array_diff(scandir($path), array('.', '..')) as $entry) {
        removeTree($path . '/' . $entry);
    }

    rmdir($path);
}
