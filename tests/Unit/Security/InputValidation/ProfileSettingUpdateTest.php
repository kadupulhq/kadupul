<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * auth_profile.php?action=update_data saves one user setting per request as
 * the settings form changes. It stored any value for any known setting and
 * skipped the graph_settings permission that form_save() checks, so a user
 * could store text that later reaches script blocks, HTML attributes and
 * rrdtool, or change settings the form never showed them. action=save sends
 * the whole form through save_user_settings(), which stored any drop-down
 * value it was given, so the same check applies there.
 *
 * The shipped functions run in a child process with the database and
 * permission helpers stubbed. The field definitions mirror
 * include/global_settings.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/AuthEntryProbe.php';
require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function profile_setting_prelude() : string {
	return <<<'PHP'
<?php
$scenario = json_decode(stream_get_contents(STDIN), true);

$_SESSION = array('sess_user_id' => 42);
$GLOBALS['writes'] = array();

$settings_user = array(
	'general' => array(
		'selected_theme'   => array('method' => 'drop_array', 'default' => 'modern', 'array' => array('classic' => 'Classic', 'modern' => 'Modern')),
		'show_graph_title' => array('method' => 'checkbox', 'default' => ''),
		'page_refresh'     => array('method' => 'drop_array', 'default' => '300', 'array' => array(15 => '15 Seconds', 300 => '5 Minutes')),
		'user_language'    => array('method' => 'drop_language', 'default' => 'en-US', 'array' => array('en-US' => 'English', 'de-DE' => 'German')),
	),
	'timespan' => array(
		'default_rra_id'  => array('method' => 'drop_sql', 'sql' => 'SELECT id, name FROM data_source_profiles_rra ORDER BY steps', 'default' => '1'),
		'day_shift_start' => array('method' => 'textbox', 'default' => '07:00', 'max_length' => '5'),
	),
	'tree' => array(
		'default_tree_id' => array('method' => 'drop_sql', 'sql' => 'SELECT id,name FROM graph_tree ORDER BY name', 'default' => '0'),
		'min_tree_width'  => array('method' => 'textbox', 'default' => '170', 'max_length' => '5'),
	),
	'thumbnail' => array(
		'thumbnail_sections' => array('method' => 'checkbox_group', 'items' => array('thumbnail_section_preview' => array('default' => 'on'))),
	),
	'fonts' => array(
		'title_font' => array('method' => 'font', 'max_length' => '100'),
	),
);

if (isset($scenario['field'])) { $settings_user['plugins'][$scenario['name']] = $scenario['field']; }

function is_view_allowed($view) {
	return $view == 'graph_settings' && $GLOBALS['scenario']['graph_settings'];
}

function is_tree_allowed($tree_id, $user_id = 0) {
	return in_array((int) $tree_id, array(4), true);
}

function db_fetch_assoc($sql) {
	/* every tree the scenarios name exists; is_tree_allowed() decides access */
	if (strpos($sql, 'graph_tree') !== false) {
		return array(array('id' => 1, 'name' => 'Main'), array('id' => 4, 'name' => 'Core'), array('id' => 5, 'name' => 'Private'));
	}

	return array(array('id' => 1, 'name' => 'Daily'), array('id' => 2, 'name' => 'Weekly'));
}

function db_fetch_cell_prepared($sql, $params = array()) {
	/* colors 3 and 7 exist; branch 12 is in tree 4 */
	if (strpos($sql, 'FROM colors') !== false) {
		return in_array($params[0], array('3', '7'), true) ? $params[0] : false;
	}

	if (strpos($sql, 'FROM graph_tree_items') !== false) {
		return $params[0] === '12' && (string) $params[1] === '4' ? '12' : false;
	}

	return false;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['writes'][] = $params;

	return true;
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

PHP;
}

function profile_setting_update(string $name, $value, bool $graph_settings = true, ?array $field = null) : array {
	$profile = file_get_contents(dirname(__DIR__, 4) . '/auth_profile.php');
	$source  = profile_setting_prelude();

	foreach (array('api_auth_update_user_setting', 'api_auth_user_setting_valid') as $function) {
		$source .= cacti_test_function_source($profile, $function) . "\n\n";
	}

	$functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

	if (strpos($functions, "\nfunction user_setting_value_allowed(") !== false) {
		$source .= cacti_test_function_source($functions, 'user_setting_value_allowed') . "\n\n";
	}

	$source .= "api_auth_update_user_setting(\$scenario['name'], \$scenario['value']);\n";
	$source .= "print json_encode(array('writes' => \$GLOBALS['writes']));\n";

	return cacti_test_run_php_source($source, array('name' => $name, 'value' => $value, 'graph_settings' => $graph_settings, 'field' => $field))['writes'];
}

test('values the settings form offers are saved', function () {
	$accepted = array(
		array('selected_theme', 'classic'),
		array('show_graph_title', 'on'),
		array('show_graph_title', ''),
		array('page_refresh', '15'),
		array('user_language', 'de-DE'),
		array('default_rra_id', '2'),
		array('default_tree_id', '4'),
		array('default_tree_id', '0'),
		array('day_shift_start', '08:30'),
		array('min_tree_width', '200'),
		array('title_font', 'DejaVu Sans'),
	);

	foreach ($accepted as $case) {
		expect(profile_setting_update($case[0], $case[1]))->toBe(array(array($case[0], $case[1], 42)), $case[0]);
	}
});

test('values the settings form could not submit are dropped', function () {
	$refused = array(
		array('min_tree_width', '1;alert(document.domain)//'),
		array('min_tree_width', '123456'),
		array('page_refresh', '1;alert(1)'),
		array('show_graph_title', 'yes'),
		array('selected_theme', '../../include'),
		array('user_language', 'xx-XX'),
		array('default_rra_id', '99'),
		array('default_rra_id', '1 OR 1=1'),
		array('default_tree_id', '5'),
		array('day_shift_start', '07:00:00'),
	);

	foreach ($refused as $case) {
		expect(profile_setting_update($case[0], $case[1]))->toBe(array(), $case[0] . '=' . $case[1]);
	}
});

test('a value that is not a single string is dropped', function () {
	expect(profile_setting_update('show_graph_title', array('on')))->toBe(array());
});

test('a name that is not a user setting is ignored', function () {
	expect(profile_setting_update('admin_user', '1'))->toBe(array())
		->and(profile_setting_update('thumbnail_sections', 'on'))->toBe(array());
});

test('a user without graph_settings can not change settings', function () {
	expect(profile_setting_update('show_graph_title', 'on', false))->toBe(array());
});

test('a user without graph_settings still edits their name and email as before', function () {
	expect(profile_setting_update('full_name', 'Alice Example', false))->toBe(array(array('Alice Example', 42)))
		->and(profile_setting_update('email_address', 'alice@example.com', false))->toBe(array(array('alice@example.com', 42)));
});

function profile_form_save(array $request, $session_user = 42, string $call = 'form_save();', ?array $plugin = null) : array {
	$profile   = file_get_contents(dirname(__DIR__, 4) . '/auth_profile.php');
	$functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');
	$source    = profile_setting_prelude();

	$source .= <<<'PHP'
$GLOBALS['saved']    = array();
$GLOBALS['messages'] = array();
$_SESSION['sess_user_id'] = $scenario['session_user'];

function cacti_log($message, $output = false, $facility = '') {
}

function isset_request_var($name) {
	return isset($GLOBALS['scenario']['request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['scenario']['request'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['scenario']['request'][$name] = $value;
}

function set_user_setting($name, $value, $user = -1) {
	$GLOBALS['saved'][$name] = array($value, $user);
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['messages'][] = $id;
}

function api_plugin_hook($name) {
}


PHP;

	foreach (array('form_save', 'api_auth_user_setting_valid') as $function) {
		$source .= cacti_test_function_source($profile, $function) . "\n\n";
	}

	foreach (array('settings_user_id_is_valid', 'save_user_settings', 'is_error_message', 'user_setting_value_allowed') as $function) {
		if (strpos($functions, "\nfunction $function(") !== false) {
			$source .= cacti_test_function_source($functions, $function) . "\n\n";
		}
	}

	$source .= $call . "\n";
	$source .= "print json_encode(array('saved' => \$GLOBALS['saved'], 'messages' => \$GLOBALS['messages'], 'error_fields' => array_keys(\$_SESSION['sess_error_fields'] ?? array()), 'field_values' => \$_SESSION['sess_field_values'] ?? array()));\n";

	$scenario = array('request' => array('tab' => 'general') + $request, 'graph_settings' => true, 'session_user' => $session_user);

	if ($plugin !== null) {
		$scenario += $plugin;
	}

	return cacti_test_run_php_source($source, $scenario);
}

$validForm = array(
	'selected_theme'  => 'classic',
	'page_refresh'    => '15',
	'user_language'   => 'de-DE',
	'default_rra_id'  => '2',
	'default_tree_id' => '4',
	'day_shift_start' => '08:30',
);

test('the settings form saves the drop-down values it offers as before', function () use ($validForm) {
	$result = profile_form_save($validForm);

	/* the fields left out of the request are written as save_user_settings() always wrote them */
	expect($result['saved'])->toBe(array(
		'selected_theme'            => array('classic', 42),
		'show_graph_title'          => array('', 42),
		'page_refresh'              => array('15', 42),
		'user_language'             => array('de-DE', 42),
		'default_rra_id'            => array('2', 42),
		'day_shift_start'           => array('08:30', 42),
		'default_tree_id'           => array('4', 42),
		'min_tree_width'            => array('170', 42),
		'thumbnail_section_preview' => array('', 42),
	))
		->and($result['messages'])->toBe(array(1))
		->and($result['error_fields'])->toBe(array());
});

test('the settings form saves for a session user id above the old smallint column', function () use ($validForm) {
	$result = profile_form_save($validForm, 70000);

	expect($result['saved']['selected_theme'])->toBe(array('classic', 70000))
		->and($result['saved']['default_tree_id'])->toBe(array('4', 70000))
		->and($result['messages'])->toBe(array(1))
		->and($result['error_fields'])->toBe(array());
});

test('the settings form reports a session user id settings_user cannot hold as a save failure', function () use ($validForm) {
	/* settings_user.user_id is mediumint unsigned, as user_auth.id is */
	$result = profile_form_save($validForm, 16777216);

	expect($result['saved'])->toBe(array())
		->and($result['error_fields'])->toBe(array('id'))
		->and($result['messages'])->toBe(array(35));
});

test('the settings form drops a drop-down value it could not submit and saves the rest', function () use ($validForm) {
	$refused = array(
		'selected_theme'  => '../../include',
		'page_refresh'    => '1;alert(1)',
		'user_language'   => 'xx-XX',
		'default_rra_id'  => '1 OR 1=1',
		'default_tree_id' => '5',
	);

	foreach ($refused as $name => $value) {
		$result = profile_form_save(array($name => $value) + $validForm);

		expect(array_key_exists($name, $result['saved']))->toBeFalse($name . '=' . $value)
			->and($result['error_fields'])->toBe(array($name))
			->and($result['messages'])->toBe(array(35, 3));

		foreach (array_diff_key($validForm, array($name => true)) as $other => $kept) {
			expect($result['saved'][$other] ?? null)->toBe(array($kept, 42), $other);
		}
	}
});


test('plugin fields save offered values and refuse values their form cannot submit', function ($field, $accepted, $refused) {
	expect(profile_setting_update('plugin_setting', $accepted, true, $field))->toBe(array(array('plugin_setting', $accepted, 42)))
		->and(profile_setting_update('plugin_setting', $refused, true, $field))->toBe(array())
		->and(profile_setting_update('plugin_setting', $accepted, false, $field))->toBe(array());
})->with(array(
	'callback' => array(array('method' => 'drop_callback', 'sql' => 'SELECT id, name FROM plugin_choices'), '2', '99'),
	'radio' => array(array('method' => 'radio', 'items' => array(array('radio_value' => 'safe', 'radio_caption' => 'Safe'))), 'safe', 'absent'),
	'password' => array(array('method' => 'textbox_password', 'max_length' => 8), 'sample', 'oversized'),
	'textarea' => array(array('method' => 'textarea', 'textarea_rows' => 3, 'textarea_cols' => 40), "line one\r\nline two\twith a tab", "bell\x07"),
	'textarea over the column' => array(array('method' => 'textarea', 'textarea_rows' => 3, 'textarea_cols' => 40), str_repeat('a', 4096), str_repeat('a', 4097)),
	'multiple select' => array(array('method' => 'drop_multi', 'array' => array('cpu' => 'CPU', 'mem' => 'Memory')), 'cpu,mem', 'cpu,disk'),
	'color' => array(array('method' => 'drop_color', 'default' => '0'), '7', '9'),
	'color none' => array(array('method' => 'drop_color'), '0', '7x'),
	'tree branch' => array(array('method' => 'drop_tree', 'tree_id' => 4), '12', '13'),
	'template checkbox' => array(array('method' => 'template_checkbox'), 'on', 'yes'),
	'path' => array(array('method' => 'filepath', 'max_length' => 255), '/usr/bin/plugin tool', "/tmp/x\n"),
));

test('plugin fields of a method the form library does not draw are refused', function () {
	expect(profile_setting_update('plugin_setting', 'x', true, array('method' => 'file')))->toBe(array())
		->and(profile_setting_update('plugin_setting', 'x', true, array('method' => 'not_a_method')))->toBe(array());
});

test('the settings form saves a plugin multiple select comma joined and refuses an item it does not offer', function () use ($validForm) {
	$field = array('name' => 'plugin_items', 'field' => array('method' => 'drop_multi', 'array' => array('cpu' => 'CPU', 'mem' => 'Memory')));

	$saved = profile_form_save($validForm + array('plugin_items' => array('cpu', 'mem')), 42, 'form_save();', $field);
	$refused = profile_form_save($validForm + array('plugin_items' => array('cpu', 'disk')), 42, 'form_save();', $field);

	expect($saved['saved']['plugin_items'])->toBe(array('cpu,mem', 42))
		->and($refused['saved'])->not->toHaveKey('plugin_items')
		->and($refused['error_fields'])->toBe(array('plugin_items'));
});

test('the settings form saves plugin textarea and color fields', function () use ($validForm) {
	$text  = profile_form_save($validForm + array('plugin_note' => "first\r\nsecond"), 42, 'form_save();', array('name' => 'plugin_note', 'field' => array('method' => 'textarea', 'textarea_rows' => 2, 'textarea_cols' => 20)));
	$color = profile_form_save($validForm + array('plugin_color' => '3'), 42, 'form_save();', array('name' => 'plugin_color', 'field' => array('method' => 'drop_color', 'default' => '0')));

	expect($text['saved']['plugin_note'])->toBe(array("first\r\nsecond", 42))
		->and($text['error_fields'])->toBe(array())
		->and($color['saved']['plugin_color'])->toBe(array('3', 42))
		->and($color['error_fields'])->toBe(array());
});

test('a mismatched plugin password is flagged and not kept for the form to show again', function () use ($validForm) {
	$field  = array('name' => 'plugin_secret', 'field' => array('method' => 'textbox_password', 'max_length' => 64));
	$result = profile_form_save($validForm + array('plugin_secret' => 'first-entry', 'plugin_secret_confirm' => 'second-entry'), 42, 'form_save();', $field);

	expect($result['error_fields'])->toBe(array('plugin_secret'))
		->and($result['saved'])->not->toHaveKey('plugin_secret')
		->and(json_encode($result['field_values']))->not->toContain('entry');
});

test('plugin file selections match the rendered directory and exclusions', function () {
	$directory = sys_get_temp_dir() . '/kadupul-profile-files-' . bin2hex(random_bytes(8));
	expect(mkdir($directory, 0700))->toBeTrue();
	try {
		expect(file_put_contents($directory . '/offered', 'fixture'))->toBe(7)
			->and(file_put_contents($directory . '/excluded', 'fixture'))->toBe(7);
		$field = array('method' => 'drop_files', 'directory' => $directory, 'exclusions' => array('excluded'));
		expect(profile_setting_update('plugin_file', 'offered', true, $field))->toBe(array(array('plugin_file', 'offered', 42)));
		foreach (array('excluded', 'missing', '.', '..', '../offered') as $value) {
			expect(profile_setting_update('plugin_file', $value, true, $field))->toBe(array());
		}
		expect(profile_setting_update('plugin_file', 'offered', false, $field))->toBe(array());
	} finally {
		foreach (array('offered', 'excluded') as $file) { if (is_file($directory . '/' . $file)) { unlink($directory . '/' . $file); } }
		rmdir($directory);
	}
});

/* free text is checked too, and the same rules hold where an administrator
 * saves another user's settings through save_user_settings() in user_admin.php */
test('update_data refuses markup, quotes and control characters in free-text settings', function (string $name, string $value) {
	expect(profile_setting_update($name, $value))->toBe(array());
})->with(array(
	'markup in a font' => array('title_font', '"><b>x'),
	'quote in a font'  => array('title_font', "x'y"),
	'markup in a time' => array('day_shift_start', '<b>'),
	'control in a time' => array('day_shift_start', "7\n00"),
));

test('update_data still saves an ordinary font and time', function () {
	expect(profile_setting_update('title_font', '/usr/share/fonts/DejaVuSans.ttf'))->toBe(array(array('title_font', '/usr/share/fonts/DejaVuSans.ttf', 42)))
		->and(profile_setting_update('day_shift_start', '08:30'))->toBe(array(array('day_shift_start', '08:30', 42)));
});

test('the settings form flags free text it could not submit and saves the rest', function () use ($validForm) {
	$result = profile_form_save(array('day_shift_start' => '<b>', 'title_font' => "x'y") + $validForm);

	expect($result['saved'])->not->toHaveKey('day_shift_start')
		->and($result['saved'])->not->toHaveKey('title_font')
		->and($result['saved']['selected_theme'])->toBe(array('classic', 42))
		->and($result['error_fields'])->toBe(array('day_shift_start', 'title_font'))
		->and($result['messages'])->toContain(35)
		->and($result['messages'])->not->toContain(1);
});

test('saving another user\'s settings stores only values the form could submit', function () {
	$result = profile_form_save(array('selected_theme' => 'classic', 'page_refresh' => '1', 'default_rra_id' => '9', 'title_font' => '"><b>x', 'min_tree_width' => '250'), 42, 'save_user_settings(70);');

	expect($result['saved']['selected_theme'])->toBe(array('classic', 70))
		->and($result['saved']['min_tree_width'])->toBe(array('250', 70))
		->and($result['saved'])->not->toHaveKey('page_refresh')
		->and($result['saved'])->not->toHaveKey('default_rra_id')
		->and($result['saved'])->not->toHaveKey('title_font')
		->and($result['error_fields'])->toBe(array('page_refresh', 'default_rra_id', 'title_font'));
});

test('a custom field value is refused on save', function () use ($validForm) {
	$field = array('method' => 'custom', 'value' => '<span>plugin markup</span>');

	expect(profile_setting_update('plugin_markup', '<b>x</b>', true, $field))->toBe(array())
		->and(profile_setting_update('plugin_markup', 'plain', true, $field))->toBe(array());

	$result = profile_form_save($validForm + array('plugin_markup' => '<b>x</b>'), 42, 'form_save();', array('name' => 'plugin_markup', 'field' => $field));

	expect($result['saved'])->not->toHaveKey('plugin_markup')
		->and($result['error_fields'])->toBe(array('plugin_markup'));
});

test('path settings refuse the characters free text refuses', function () {
	foreach (array('filepath', 'dirpath') as $method) {
		expect(profile_setting_update('plugin_path', "/opt/x'><b>", true, array('method' => $method)))->toBe(array())
			->and(profile_setting_update('plugin_path', '/opt/plugin data', true, array('method' => $method)))->toBe(array(array('plugin_path', '/opt/plugin data', 42)));
	}
});

/* the loop each settings page uses to fill its fields from settings_user */
function profile_settings_form_fields(string $page, string $anchor) : array {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $page);
	$loop   = test_php_block_source($source, 'foreach ($tab_fields as $field_name => $field_array)', $anchor);

	$program = '<?php '
		. '$_SESSION = array("sess_user_id" => 42);'
		. 'function get_request_var($n, $d = "") { return "42"; }'
		. 'function graph_config_value_exists($n, $u) { return true; }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function db_fetch_cell_prepared($sql, $p = array()) { return "<script>stored</script>"; }'
		. 'function db_fetch_row_prepared($sql, $p = array()) { return array("value" => "<script>stored</script>"); }'
		. '$settings_user = array("plugins" => array('
		. '  "plugin_markup" => array("method" => "custom", "value" => "<span>plugin markup</span>"),'
		. '  "plugin_note" => array("method" => "textarea"),'
		. '));'
		. 'foreach ($settings_user as $tab_short_name => $tab_fields) { $form_array = array();'
		. $loop
		. ' $fields[$tab_short_name] = $form_array; }'
		. 'echo json_encode($fields["plugins"]);';

	return cacti_test_run_php_source($program, array());
}

test('the settings pages never put a stored setting into a custom field', function (string $page, string $anchor) {
	$fields = profile_settings_form_fields($page, $anchor);

	expect($fields['plugin_markup']['value'])->toBe('<span>plugin markup</span>')
		->and($fields['plugin_note']['value'])->toBe('<script>stored</script>');
})->with(array(
	'Edit Profile'           => array('auth_profile.php', 'function settings()'),
	'User Management'        => array('user_admin.php', 'function settings_edit('),
));

test('a stored textarea setting is printed escaped', function () {
	$lib = file_get_contents(dirname(__DIR__, 4) . '/lib/html_form.php');

	$program = '<?php ' . test_php_function_source($lib, 'form_text_area')
		. 'ob_start(); form_text_area("plugin_note", "</textarea><script>stored</script>", 3, 40, "");'
		. 'echo json_encode(array("html" => ob_get_clean()));';

	$html = cacti_test_run_php_source($program, array())['html'];

	expect($html)->not->toContain('<script>')
		->and($html)->toContain('&lt;/textarea&gt;&lt;script&gt;stored');
});
