<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ThemeSelectedFallback;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
function read_config_option(string $name)
{
    return $GLOBALS['theme_selected_fallback']['configured'];
}
function db_table_exists(string $table): bool
{
    return true;
}
function db_fetch_cell_prepared(string $query, array $params)
{
    return $GLOBALS['theme_selected_fallback']['user_theme'];
}
function db_execute_prepared(string $query, array $params): bool
{
    $GLOBALS['theme_selected_fallback']['updates'][] = $params;

    return true;
}
function file_exists(string $path): bool
{
    return in_array($path, $GLOBALS['theme_selected_fallback']['files'], true);
}
$source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
if ($source === false) {
    throw new \RuntimeException('Unable to read lib/functions.php');
}
eval('namespace Kadupul\\Tests\\ThemeSelectedFallback;' . \test_php_function_source($source, 'get_selected_theme'));

// nosemgrep: php.lang.security.eval-use.eval-use

beforeEach(function (): void {
    $GLOBALS['config'] = ['base_path' => '/cacti'];
    $GLOBALS['themes'] = ['classic' => 'Classic'];
    $GLOBALS['theme_selected_fallback'] = [
        'configured' => 'invalid/theme',
        'user_theme' => '../../etc/passwd',
        'files' => [],
        'updates' => [],
    ];
    $_SESSION = ['sess_user_id' => 7];
});

test('invalid persisted theme falls back to classic when no theme has a stylesheet', function (): void {
    expect(get_selected_theme())->toBe('classic')
        ->and($_SESSION['selected_theme'])->toBe('classic')
        ->and($GLOBALS['theme_selected_fallback']['updates'])->toBe([['classic', 7]]);
});

test('invalid configured theme falls back without logged in user', function (): void {
    $GLOBALS['theme_selected_fallback']['user_theme'] = '';
    $_SESSION = [];

    expect(get_selected_theme())->toBe('classic')
        ->and($_SESSION['selected_theme'])->toBe('classic')
        ->and($GLOBALS['theme_selected_fallback']['updates'])->toBe([]);
});

test('invalid scalar and non scalar session themes fall back safely', function (): void {
    $GLOBALS['theme_selected_fallback']['user_theme'] = '';
    unset($_SESSION['sess_user_id']);

    foreach (['../../etc/passwd', ['unexpected']] as $requestedTheme) {
        $_SESSION['selected_theme'] = $requestedTheme;

        expect(get_selected_theme())->toBe('classic')
            ->and($_SESSION['selected_theme'])->toBe('classic');
    }

    expect($GLOBALS['theme_selected_fallback']['updates'])->toBe([]);
});

test('valid session theme returns before reading persisted settings', function (): void {
    $GLOBALS['themes']['modern'] = 'Modern';
    $GLOBALS['theme_selected_fallback']['files'] = ['/cacti/include/themes/modern/main.css'];
    $_SESSION['selected_theme'] = 'modern';

    expect(get_selected_theme())->toBe('modern')
        ->and($GLOBALS['theme_selected_fallback']['updates'])->toBe([]);
});

test('valid persisted user theme is used when stylesheet exists', function (): void {
    $GLOBALS['themes']['modern'] = 'Modern';
    $GLOBALS['theme_selected_fallback']['user_theme'] = 'modern';
    $GLOBALS['theme_selected_fallback']['files'] = ['/cacti/include/themes/modern/main.css'];
    unset($_SESSION['selected_theme']);

    expect(get_selected_theme())->toBe('modern')
        ->and($_SESSION['selected_theme'])->toBe('modern')
        ->and($GLOBALS['theme_selected_fallback']['updates'])->toBe([]);
});
