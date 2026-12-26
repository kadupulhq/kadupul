<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Unit\IconAccessibleName;

use DOMDocument;
use DOMElement;
use DOMXPath;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/*
 * Icon-only controls need a name that does not come from the glyph. Under
 * Font Awesome 7 the ::before content is announced as "", and the theme CSS
 * hides the Console tab's text, so without an aria-label these read as
 * unnamed links and empty table cells.
 */

const STUBS = <<<'PHP'
        $config = array('poller_id' => 1, 'connection' => 'online', 'url_path' => '/');
        $tabs_left = array();
        $help_file = 'graphs.html';
        $realms = array(8 => true, 28 => true);
        define('POLLER_VERBOSITY_MEDIUM', 3);
        function __($text) { $args = func_get_args(); array_shift($args); return $args ? vsprintf($text, $args) : $text; }
        function __esc() { return htmlspecialchars(call_user_func_array('__', func_get_args()), ENT_QUOTES); }
        function get_current_page() { return 'graph_templates.php'; }
        function isempty_request_var($name) { return true; }
        function isset_request_var($name) { return false; }
        function get_nfilter_request_var($name) { return ''; }
        function clean_up_name($name) { return $name; }
        function html_help_page($page) { return $GLOBALS['help_file']; }
        function is_realm_allowed($realm) { return $GLOBALS['realms'][$realm] ?? false; }
        function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
        function get_selected_theme() { return 'midwinter'; }
        function is_console_page($page) { return true; }
        function api_plugin_hook($name) {}
        function db_fetch_assoc($sql) { return array(); }
        function dsv_log($function, $message, $level) {}
        PHP;

test('add and help links are named and hide their glyph', function (): void {
    $html = render(
        array('html_escape', 'html_safe_href', 'html_start_box'),
        'html_start_box("Graph Templates", "100%", "", "3", "center", "graph_templates.php?action=template_edit");'
    );

    expect(linkNames($html))->toBe(array('Get Page Help', 'Add'))
        ->and(visibleGlyphCount($html))->toBe(0);
});

test('add links use the caller label or title', function (): void {
    $html = render(
        array('html_escape', 'html_safe_href', 'html_start_box'),
        '$GLOBALS["help_file"] = false;'
        . 'html_start_box("Graph Templates", "100%", "", "3", "center", "graph_templates.php?action=template_edit", "New");'
        . 'html_start_box("Devices", "100%", "", "3", "center", array('
        . 'array("href" => "host.php?action=edit", "title" => "Create Device"),'
        . 'array("id" => "import", "class" => "fa fa-upload")));'
    );

    expect(linkNames($html))->toBe(array('New', 'Create Device', 'Add'))
        ->and(visibleGlyphCount($html))->toBe(0);
});

test('add labels keep quotes inside the attribute', function (): void {
    $html = render(
        array('html_escape', 'html_safe_href', 'html_start_box'),
        '$GLOBALS["help_file"] = false;'
        . 'html_start_box("Trees", "100%", "", "3", "center", "tree.php?action=edit", "Ajouter l\'arbre");'
        . 'html_start_box("Trees", "100%", "", "3", "center", array('
        . 'array("href" => "tree.php?action=edit", "title" => htmlspecialchars("Add \"Tree\"", ENT_QUOTES))));'
    );

    expect(linkNames($html))->toBe(array('Ajouter l\'arbre', 'Add "Tree"'))
        ->and($html)->not->toInclude('&amp;', 'labels already escaped with __esc stay single-encoded');
});

test('add links drop script and data urls', function (): void {
    $html = render(
        array('html_escape', 'html_safe_href', 'html_start_box'),
        '$GLOBALS["help_file"] = false;'
        . 'foreach (array("javascript:alert(1)", " JavaScript:alert(1)", "java\tscript:alert(1)",'
        . ' "&#106;avascript:alert(1)", "&#106avascript:alert(1)", "&#x6Avascript:alert(1)",'
        . ' "javascript&#58alert(1)", "java&#9script:alert(1)",'
        . ' "javascript&colon;alert(1)", "data:text/html,<script>alert(1)</script>") as $url) {'
        . 'html_start_box("Graphs", "100%", "", "3", "center", $url);'
        . 'html_start_box("Graphs", "100%", "", "3", "center", array(array("href" => $url)));'
        . '}'
        . 'html_start_box("Graphs", "100%", "", "3", "center", "graphs.php?action=edit&id=1");'
        . 'html_start_box("Graphs", "100%", "", "3", "center", array(array("href" => "https://example.com/graphs.php")));'
    );

    $hrefs = array();
    foreach ((new DOMXPath(document($html)))->query("//span[@class='cactiFilterAdd']/a") as $link) {
        expect($link)->toBeInstanceOf(DOMElement::class);
        $hrefs[] = $link->getAttribute('href');
    }

    expect($hrefs)->toBe(array_merge(array_fill(0, 20, '#'), array('graphs.php?action=edit&id=1', 'https://example.com/graphs.php')));
});

test('untitled box renders no icon links', function (): void {
    $html = render(
        array('html_escape', 'html_safe_href', 'html_start_box'),
        'html_start_box("", "100%", "", "3", "center", "graph_templates.php?action=template_edit");'
    );

    expect(linkNames($html))->toBe(array());
});

test('console tab and submenus are named', function (): void {
    $html = render(array('html_escape', 'html_show_tabs_left'), 'html_show_tabs_left();');

    expect(linkNames($html))->toBe(array('Console', 'Console', 'Show All'))
        ->and(visibleGlyphCount($html))->toBe(0);

    $xpath = new DOMXPath(document($html));
    $tab = $xpath->query("//a[@id='tab-console']")->item(0);
    expect($tab)->toBeInstanceOf(DOMElement::class)
        ->and($tab->getAttribute('role'))->toBe('tab')
        ->and($tab->getAttribute('aria-label'))->toBe('Console', 'themes hide .text_tab-console');
});

/** @param list<string> $functions */
function render(array $functions, string $call): string
{
    $root = dirname(__DIR__, 2);
    $sources = array(
        'html_escape_charset' => 'lib/html.php',
        'html_escape' => 'lib/html.php',
        'html_start_box' => 'lib/html.php',
        'html_safe_href' => 'lib/html.php',
        'html_show_tabs_left' => 'lib/html.php',
        'html_icon_registry' => 'lib/html.php',
        'html_icon_class' => 'lib/html.php',
        'html_icon' => 'lib/html.php',
    );

    // html_icon() reads config/icons.json through the Composer autoloader.
    $script = 'require ' . var_export($root . '/include/vendor/autoload.php', true) . ';'
        . STUBS
        . "\n\$config['base_path'] = " . var_export($root, true) . ';';
    if (in_array('html_escape', $functions, true)) {
        array_unshift($functions, 'html_escape_charset');
        array_push($functions, 'html_icon_registry', 'html_icon_class', 'html_icon');
    }
    foreach ($functions as $function) {
        $source = file_get_contents($root . '/' . $sources[$function]);
        expect($source)->toBeString();
        $script .= "\n" . test_php_function_source($source, $function);
    }

    $pipes = array();
    $process = proc_open(
        array(PHP_BINARY, '-r', $script . "\n" . $call),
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

function document(string $html): DOMDocument
{
    $document = new DOMDocument();
    expect($document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR))->toBeTrue();

    return $document;
}

/**
 * Name of every link whose visible content is only an icon, as a screen
 * reader computes it: aria-label wins, otherwise the text that is not
 * aria-hidden.
 *
 * @return list<string>
 */
function linkNames(string $html): array
{
    $xpath = new DOMXPath(document($html));
    $names = array();

    foreach ($xpath->query('//a[.//i or .//span[contains(@class, "glyph_")]]') as $link) {
        expect($link)->toBeInstanceOf(DOMElement::class);
        if ($link->hasAttribute('aria-label')) {
            $names[] = $link->getAttribute('aria-label');

            continue;
        }

        $text = '';
        foreach ($xpath->query('.//text()[not(ancestor::*[@aria-hidden="true"])]', $link) as $node) {
            $text .= $node->textContent;
        }
        $names[] = trim($text);
    }

    return $names;
}

function visibleGlyphCount(string $html): int
{
    $xpath = new DOMXPath(document($html));

    return $xpath->query('//a//i[not(@aria-hidden="true")] | //a//span[contains(@class, "glyph_")][not(@aria-hidden="true")]')->length;
}
