<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
$root = dirname(__DIR__, 2);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
if (isset($argv[2])) {
    define('FORM_RENDERER_TEST_COVERAGE', true);
    define('RRD_TEST_COVERAGE_DIRECTORY', $argv[2]);
    require __DIR__ . '/rrd-process-coverage.php';
}
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/headers_secure.php';
require $root . '/lib/html.php';
require $root . '/lib/html_utility.php';
function __($message, ...$arguments)
{
    return $arguments ? vsprintf($message, $arguments) : $message;
}
function __esc($message)
{
    return cacti_html_context_escape($message, CACTI_ESC_ELEMENT);
}
require $root . '/lib/html_form.php';
function db_fetch_cell_prepared($sql, $params)
{
    $statement = $GLOBALS['db']->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}
function db_fetch_assoc($sql)
{
    return $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

$_SESSION = $scenario['session'] ?? array();
ob_start();
if (isset($scenario['actions'])) {
    $config = array('is_web' => false, 'config_options_array' => array('hide_form_description' => 'off'));
    $fields = array('choice' => array('method' => 'checkbox', 'friendly_name' => 'Choice', 'value' => 'on'));
    if (in_array($scenario['actions'], array('change', 'both'), true)) {
        $fields['choice']['on_change'] = 'window.changeCalls++';
    }
    if (in_array($scenario['actions'], array('click', 'both'), true)) {
        $fields['refresh'] = array('method' => 'button', 'friendly_name' => 'Refresh', 'value' => 'Refresh', 'on_click' => 'window.clickCalls++');
    }
    draw_edit_form(array('config' => array('no_form_tag' => true), 'fields' => $fields));
    $firstSession = $_SESSION;
    ob_start();
    draw_edit_form(array('config' => array('no_form_tag' => true), 'fields' => array('next_choice' => array('method' => 'checkbox', 'friendly_name' => 'Next choice', 'value' => 'on'))));
    $secondHtml = ob_get_clean();
} elseif (isset($scenario['tableFilter'])) {
    require $root . '/lib/html_filter.php';
    require $root . '/lib/variables.php';
    define('VALID_HOST_FIELDS', 'description');
    $config = array('is_web' => false, 'poller_id' => 1, 'config_options_array' => array());
    $item_rows = [10 => '10', 25 => '25'];
    $filter = new CactiTableFilter('', 'devices.php?site=7', $scenario['tableFilter']);
    (new ReflectionMethod($filter, 'create_filter'))->invoke($filter);
    (new ReflectionMethod($filter, 'create_javascript'))->invoke($filter);
} elseif (!empty($scenario['controls'])) {
    $db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $db->exec("CREATE TABLE colors(id INTEGER PRIMARY KEY, hex TEXT, name TEXT); INSERT INTO colors VALUES(5,'FFFFFF','White')");
    $config = array('is_web' => false, 'config_options_array' => array('hide_form_description' => 'off'));
    $fields = array();
    foreach (array('filepath', 'font', 'file', 'drop_color') as $method) {
        $fields[$method] = array('method' => $method, 'friendly_name' => ucfirst($method), 'value' => $method === 'drop_color' ? '5' : 'saved', 'default' => '', 'form_id' => 1, 'max_length' => 64, 'accept' => '.xml');
    }
    $fields['font']['sub_checkbox'] = array('name' => 'enabled', 'value' => 'on');
    draw_edit_form(array('config' => array('no_form_tag' => true), 'fields' => $fields));
} elseif (isset($scenario['multiselect'])) {
    $db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $db->exec('CREATE TABLE settings(name TEXT PRIMARY KEY, value TEXT)');
    if (array_key_exists('setting', $scenario['multiselect'])) {
        $statement = $db->prepare('INSERT INTO settings(name, value) VALUES(?, ?)');
        $statement->execute(array('choices', $scenario['multiselect']['setting']));
    }
    $config = array('is_web' => false, 'config_options_array' => array('hide_form_description' => 'off'));
    form_start('save.php', 'multiselect');
    draw_edit_form(array('config' => array('no_form_tag' => true), 'fields' => array(
        'choices' => array('method' => 'drop_multi', 'friendly_name' => 'Choices', 'value' => $scenario['multiselect']['value'], 'array' => array('a' => 'A', 'b' => 'B', '0' => 'Zero')),
    )));
    form_end();
} elseif (isset($scenario['input'])) {
    $function = $scenario['input'] === 'directory' ? 'form_dirpath_box' : 'form_font_box';
    $function('fixture', $scenario['value'] ?? '', 'default', 64, 30, 'text', $scenario['current_id'] ?? 0);
} else {
    if (empty($scenario['orphan'])) {
        form_start($scenario['action'], $scenario['id'], $scenario['multipart'] ?? false);
        print '<input name="fixture" value="original">';
    }
    form_end($scenario['ajax'] ?? true);
}
$html = ob_get_clean();
$result = array('html' => $html, 'session' => $_SESSION);
if (isset($scenario['actions'])) {
    $result['first_session'] = $firstSession;
    $result['second_html'] = $secondHtml;
}
if (!empty($scenario['browser'])) {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $scripts = $document->getElementsByTagName('script');
    if ($scripts->length !== 1) {
        throw new RuntimeException('Expected one generated form script');
    }
    $script = $scripts->item(0);
    $result['script'] = $script->textContent;
    $result['nonce'] = $script->getAttribute('nonce');
    $script->parentNode->removeChild($script);
    $result['markup'] = $document->saveHTML();
}
echo json_encode($result, JSON_THROW_ON_ERROR);
