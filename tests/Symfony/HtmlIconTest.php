<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\HtmlIcon;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/*
 * html_icon() is the only way lib/html.php draws a registry icon, so it must
 * refuse an icon a screen reader would announce as nothing.
 */

test('labelled icons are images with a name', function (): void {
    expect(call("html_icon('add', 'Add Device')"))->toBe("<i class='fa fa-plus' role='img' aria-label='Add Device'></i>");
});

test('decorative icons are hidden', function (): void {
    expect(call("html_icon('sort-asc', '', array('aria-hidden' => 'true'))"))->toBe("<i class='fa fa-sort-up' aria-hidden='true'></i>");
});

test('the selected theme redraws an icon', function (): void {
    expect(call("html_icon('filter', '', array('aria-hidden' => 'true'))", 'midwinter'))->toBe("<i class='fas fa-sliders' aria-hidden='true'></i>")
        ->and(call("html_icon_class('filter')", 'modern'))->toBe('fa fa-filter')
        ->and(call("html_icon_class('export')", 'paw'))->toBe('fa fa-chevron-down');
});

test('extra classes and attributes are escaped', function (): void {
    expect(call("html_icon('page-previous', '', array('class' => 'previous', 'aria-hidden' => 'true', 'data-page' => \"a'b<\"))"))->toBe("<i class='fa fa-angle-double-left previous' aria-hidden='true' data-page='a&apos;b&lt;'></i>")
        ->and(call("html_icon('add', htmlspecialchars('Add \"Tree\"', ENT_QUOTES) . ' & more')"))->toBe("<i class='fa fa-plus' role='img' aria-label='Add &quot;Tree&quot; &amp; more'></i>", 'a label already escaped with __esc stays single-encoded');
});

dataset('refusals', function (): iterable {
    yield 'no label and not hidden' => ["html_icon('add', '')", "Icon add needs a label, or aria-hidden='true' if it is decorative"];
    yield 'hidden only by a falsy flag' => ["html_icon('add', '', array('aria-hidden' => 'false'))", "Icon add needs a label, or aria-hidden='true' if it is decorative"];
    yield 'labelled and hidden' => ["html_icon('add', 'Add', array('aria-hidden' => 'true'))", 'Icon add cannot be both labelled and hidden'];
    yield 'role passed as an attribute' => ["html_icon('add', 'Add', array('role' => 'button'))", 'Icon add takes its role and aria-label from the label argument'];
    yield 'aria-label passed as an attribute' => ["html_icon('add', '', array('aria-hidden' => 'true', 'aria-label' => 'Add'))", 'Icon add takes its role and aria-label from the label argument'];
    yield 'attribute name that breaks out' => ["html_icon('add', 'Add', array('x onclick' => 'y'))", 'Icon add has an invalid attribute name'];
    yield 'numeric attribute key' => ["html_icon('add', 'Add', array('title'))", 'Icon add has an invalid attribute name'];
    yield 'blank label' => ["html_icon('add', '   ')", "Icon add needs a label, or aria-hidden='true' if it is decorative"];
    yield 'event attribute' => ["html_icon('add', 'Add', array('onclick' => 'alert(1)'))", 'Icon add has an invalid attribute name'];
    yield 'mixed-case event attribute' => ["html_icon('add', 'Add', array('onClick' => 'alert(1)'))", 'Icon add has an invalid attribute name'];
    yield 'unknown name' => ["html_icon('fa-plus', 'Add')", 'Unknown icon: fa-plus'];
});

test('refuses icons without an accessible contract', function (string $call, string $message): void {
    expect(call("(function () { try { return $call; } catch (InvalidArgumentException \$e) { return get_class(\$e) . ': ' . \$e->getMessage(); } })()"))->toBe('InvalidArgumentException: ' . $message);
})->with('refusals');

test('the header hands layout js the resolved map', function (): void {
    $root = dirname(__DIR__, 2);
    $source = file_get_contents($root . '/lib/html.php');
    expect($source)->toBeString();

    // html_common_header() prints the map straight into an inline script.
    expect(test_php_function_source($source, 'html_common_header'))->toMatch('/var kadupulIcons=<\?php print json_encode\(html_icon_registry\(\)->forTheme\(\$selectedTheme\), JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT \| JSON_THROW_ON_ERROR\);\?>;/');

    $map = json_decode(call("json_encode(html_icon_registry()->forTheme('sunrise'))"), true, flags: JSON_THROW_ON_ERROR);
    expect($map['import'])->toBe('fa fa-chevron-up')
        ->and($map['add'])->toBe('fa fa-plus');
});

test('menu glyphs take registry names and plugin classes', function (): void {
    $menu = <<<'PHP'
            (function () {
                global $menu_glyphs, $user_auth_realm_filenames;
                $user_auth_realm_filenames = array('graphs.php' => 8);
                $menu_glyphs = array('Create' => 'menu-create', 'Plugin' => 'fa fa-cube', 'Odd' => "x' onmouseover='y");
                ob_start();
                draw_menu(array(
                    'Create' => array('graphs.php' => 'New Graphs'),
                    'Plugin' => array('graphs.php' => 'Plugin Page'),
                    'Other' => array('graphs.php' => 'Other Page'),
                    'Odd' => array('graphs.php' => 'Odd Page'),
                ));
                preg_match_all('/<i class="menu_glyph ([^"]*)"><\/i>/', ob_get_clean(), $glyphs);
                return implode('|', $glyphs[1]);
            })()
            PHP;
    $stubs = 'function is_realm_allowed($realm) { return true; }'
        . 'function api_user_realm_auth($file) { return true; }'
        . 'function clean_up_name($name) { return $name; }'
        . 'function get_current_page() { return "index.php"; }'
        . 'function is_menu_pick_active($url) { return false; }';

    expect(call($menu, 'modern', $stubs, array('draw_menu')))->toBe('fa fa-chart-area|fa fa-cube|fa fa-folder|x&apos; onmouseover=&apos;y')
        ->and(call($menu, 'midwinter', $stubs, array('draw_menu')))->toBe('fa fa-plus|fa fa-cube|far fa-folder|x&apos; onmouseover=&apos;y', 'midwinter redraws core menu glyphs but leaves plugin classes alone');
});

test('routed menu items follow the realm of their full path', function (): void {
    $menu = <<<'PHP'
            (function () {
                global $menu_glyphs, $user_auth_realm_filenames;
                $user_auth_realm_filenames = array('host.php' => 3, 'app.php/alerting/rules' => 29, 'app.php/alerting/incidents' => 30);
                $menu_glyphs = array();
                ob_start();
                draw_menu(array('Management' => array(
                    'host.php' => 'Devices',
                    'app.php/alerting/rules' => 'Alert Rules',
                    'app.php/alerting/incidents' => 'Alert Incidents',
                )));
                preg_match_all('/>([A-Za-z ]+)<\/a><\/li>/', ob_get_clean(), $items);
                return implode('|', $items[1]);
            })()
            PHP;
    $stubs = 'function is_realm_allowed($realm) { return in_array($realm, array(3, 30), true); }'
        . 'function api_user_realm_auth($file) { return false; }'
        . 'function clean_up_name($name) { return $name; }'
        . 'function get_current_page() { return "index.php"; }'
        . 'function is_menu_pick_active($url) { return false; }';

    // The rules page is mapped to realm 29, which this user lacks; the
    // basename "rules" alone has no mapping and used to show it to everyone.
    expect(call($menu, 'modern', $stubs, array('draw_menu')))->toBe('Devices|Alert Incidents');
});

/** @param list<string> $functions further lib/html.php functions the expression needs */
function call(string $expression, string $theme = 'modern', string $stubs = '', array $functions = array()): string
{
    $root = dirname(__DIR__, 2);
    $source = file_get_contents($root . '/lib/html.php');
    expect($source)->toBeString();

    $script = 'require ' . var_export($root . '/include/vendor/autoload.php', true) . ';'
        . '$config = array("url_path" => "/kadupul/", "base_path" => ' . var_export($root, true) . ');'
        . 'function get_selected_theme() { return ' . var_export($theme, true) . '; }'
        . $stubs;
    foreach (array_merge(array('html_escape_charset', 'html_escape', 'html_icon_registry', 'html_icon_class', 'html_icon'), $functions) as $function) {
        $script .= "\n" . test_php_function_source($source, $function);
    }

    $pipes = array();
    $process = proc_open(
        array(PHP_BINARY, '-r', $script . "\nprint $expression;"),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    expect($process)->toBeResource();

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, $error . $output)
        ->and($error)->toBe('')
        ->and($output)->toBeString();

    return $output;
}
