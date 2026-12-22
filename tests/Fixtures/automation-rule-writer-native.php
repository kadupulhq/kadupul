<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Runs the real writer functions of an automation rule page against a disposable
// database made from cacti.sql, and prints what they did as JSON: the
// redirects they issued, the messages they raised, the plugin hooks they fired
// and the calls they handed to other legacy API functions.
//
// The page's functions are cut out of the root script with test_php_function_source()
// and evaluated in a namespace, so the page's own unqualified calls to header()
// and api_plugin_hook() reach the recorders below while everything else
// (lib/database.php, lib/functions.php, lib/html_utility.php, the api_*
// functions) is the real implementation. Arguments: the page script name and a
// scenario file holding {"function": ..., "get": ..., "post": ..., "stub": [...]}.

namespace AutomationRuleFixture {
    final class Trace
    {
        /** @var list<string> */
        public static array $redirects = [];
        /** @var list<array{string, list<mixed>}> */
        public static array $hooks = [];
        /** @var list<array{string, list<mixed>}> */
        public static array $calls = [];
        /** @var list<string> */
        public static array $logs = [];
        public static bool $finished = false;
    }

    function header(string $line, bool $replace = true, int $code = 0): void
    {
        Trace::$redirects[] = $line;
    }

    // Page chrome the characterized functions hand off to; recorded, not rendered.
    function top_header(): void
    {
        Trace::$calls[] = ['top_header', []];
    }

    function bottom_footer(): void
    {
        Trace::$calls[] = ['bottom_footer', []];
    }

    function form_confirm(string $title, string $message, string $return, string $confirm): void
    {
        Trace::$calls[] = ['form_confirm', [$message, $return, $confirm]];
    }

    function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0): void
    {
        Trace::$logs[] = $environ . ': ' . $message;
    }

    function api_plugin_hook(string $name, mixed $parameter = ''): mixed
    {
        Trace::$hooks[] = [$name, [$parameter]];

        return $parameter;
    }

    function api_plugin_hook_function(string $name, mixed $parameter = ''): mixed
    {
        Trace::$hooks[] = [$name, [$parameter]];

        return $parameter;
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    $root = dirname(__DIR__, 2);
    chdir($root);
    require $root . '/include/vendor/autoload.php';
    require $root . '/include/global_constants.php';
    require $root . '/tests/Helpers/PhpSource.php';

    $page = (string) ($argv[1] ?? '');
    $scenario = json_decode((string) file_get_contents((string) ($argv[2] ?? '')), true, 512, JSON_THROW_ON_ERROR);
    $dsn = [];
    parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $dsn);
    $schema = (string) getenv('KADUPUL_TEST_SCHEMA');
    if (preg_match('/\Aautorules_[a-f0-9]{12}\z/', $schema) !== 1) {
        throw new RuntimeException('A task-owned schema is required.');
    }

    $config = ['cacti_server_os' => 'unix', 'poller_id' => 1, 'url_path' => '/', 'base_path' => $root, 'is_web' => false, 'rra_path' => $root . '/rra'];
    $database_type = 'mysql';
    $database_default = $schema;
    $database_hostname = (string) ($dsn['unix_socket'] ?? $dsn['host'] ?? 'localhost');
    $database_port = (string) ($dsn['port'] ?? '3306');
    // The test created the schema with the admin account, which is the only one with rights on it.
    $credentials = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $database_username = getenv($credentials . 'USER') ?: 'root';
    $database_password = getenv($credentials . 'PASSWORD') ?: '';
    $database_ssl = false;
    $database_retries = 2;
    $database_persist = false;

    // The plugin layer is the only collaborator replaced. The hook recorders
    // keep the names and arguments the page passes, in order.
    // Translation is not under test; the page's own text passes through unchanged.
    function __(string $text, mixed ...$arguments): string
    {
        $arguments = array_filter($arguments, static fn(mixed $argument): bool => !is_string($argument) || $argument !== 'cacti');

        return $arguments === [] ? $text : vsprintf($text, $arguments);
    }
    function __x(string $text, string $context = '', mixed ...$arguments): string
    {
        return __($text, ...$arguments);
    }
    function __n(string $singular, string $plural, int $number, mixed ...$arguments): string
    {
        return $number === 1 ? $singular : $plural;
    }
    function html_escape(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }
    function __esc(string $text, mixed ...$arguments): string
    {
        return htmlspecialchars(__($text, ...$arguments));
    }
    // The realm list only feeds the user administration arrays loaded below.
    if (isset($scenario['preview'])) {
        require_once $root . '/lib/auth.php';
    } else {
        function get_auth_realms(): array
        {
            return [];
        }
    }
    function api_plugin_hook($name, $parameter = '')
    {
        \AutomationRuleFixture\Trace::$hooks[] = [(string) $name, [$parameter]];

        return $parameter;
    }
    function api_plugin_hook_function($name, $parameter = '')
    {
        \AutomationRuleFixture\Trace::$hooks[] = [(string) $name, [$parameter]];

        return $parameter;
    }
    require $root . '/lib/database.php';
    require $root . '/lib/functions.php';
    require $root . '/lib/html_utility.php';
    require $root . '/lib/html_validate.php';
    $legacy = db_connect_real($database_hostname, $database_username, $database_password, $database_default, 'mysql', $database_port, 2);
    if (!$legacy instanceof PDO) {
        throw new RuntimeException('The disposable schema is not reachable.');
    }

    // Hooks fired while the shipped arrays loaded belong to the bootstrap, not the page.
    \AutomationRuleFixture\Trace::$hooks = [];

    $_GET = $scenario['get'] ?? [];
    $_POST = $scenario['post'] ?? [];
    $_REQUEST = array_merge($_GET, $_POST);
    $_SERVER['REQUEST_METHOD'] = $_POST === [] ? 'GET' : 'POST';
    $_SESSION = ['sess_user_id' => 1, 'sess_messages' => []];

    // API functions outside the page are the repository's own source, extracted one
    // at a time so that a heavy neighbour (a device sync) can be replaced by a recorder.
    foreach ($scenario['extract'] ?? [] as $file => $functions) {
        $library = (string) file_get_contents($root . '/' . $file);
        foreach ($functions as $function) {
            eval(test_php_function_source($library, $function));
        }
    }
    // Message texts and field definitions are the shipped ones. No HTTP session is
    // started: $no_http_headers keeps raise_message() on the in-memory $_SESSION.
    $no_http_headers = true;
    require_once $root . '/include/global_arrays.php';
    if (!empty($scenario['forms'])) {
        require_once $root . '/include/global_form.php';
    }

    $source = (string) file_get_contents($root . '/tests/Fixtures/automation-rule-writers/' . ($page === 'automation_graph_rules.php' ? 'graph' : 'tree') . '.php.txt');
    $code = '';
    foreach ($scenario['functions'] as $function) {
        $code .= test_php_function_source($source, $function) . "\n";
    }
    // Test-only code: the evaluated source is this repository's own page, cut out by the
    // token-aware extractor, and the stub names come from the in-tree scenario list.
    // Stubs the scenario asks for replace API functions whose own behavior is
    // outside the page (and is characterized with that function).
    foreach ($scenario['stub'] ?? [] as $function) {
        if (function_exists($function)) {
            throw new RuntimeException('Cannot stub an already loaded function: ' . $function);
        }
        eval('function ' . $function . '(...$arguments) { \AutomationRuleFixture\Trace::$calls[] = [' . var_export($function, true) . ', $arguments]; return true; }');
    }
    foreach ($scenario['globals'] ?? [] as $name => $value) {
        $GLOBALS[$name] = $value;
    }
    eval('namespace AutomationRuleFixture;' . $code);

    $result = null;
    $finish = static function () use ($scenario, $legacy, &$result): void {
        if (\AutomationRuleFixture\Trace::$finished) {
            return;
        }
        \AutomationRuleFixture\Trace::$finished = true;
        // Whatever the page printed (an exit leaves the buffer open) is reported, not mixed into the JSON.
        $printed = '';
        while (ob_get_level() > 0) {
            $printed = ob_get_clean() . $printed;
        }
        $tables = [];
        foreach ($scenario['dump'] as $table => $order) {
            $tables[$table] = $legacy->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode([
            'output' => $printed,
            'redirects' => \AutomationRuleFixture\Trace::$redirects,
            'hooks' => \AutomationRuleFixture\Trace::$hooks,
            'calls' => \AutomationRuleFixture\Trace::$calls,
            'logs' => \AutomationRuleFixture\Trace::$logs,
            'result' => $result,
            'messages' => $_SESSION['sess_messages'] ?? [],
            'errors' => $_SESSION['sess_error_fields'] ?? [],
            'tables' => $tables,
        ], JSON_THROW_ON_ERROR);
    };
    // Hooks fired while the shipped arrays loaded belong to the bootstrap, not the page.
    \AutomationRuleFixture\Trace::$hooks = [];
    register_shutdown_function($finish);
    ob_start();
    if (isset($scenario['preview'])) {
        require_once $root . '/lib/api_automation.php';
        $settings_user = [];
        $config['library_path'] = $root . '/lib';
        require_once $root . '/lib/data_query.php';
        require_once $root . '/lib/automation_rule_preview.php';
        [$family, $id, $panel, $options] = $scenario['preview'];
        $result = automation_rule_preview($family, $id, $panel, \Kadupul\Automation\Domain\RulePreviewFilters::from($options));
    } elseif (isset($scenario['call'])) {
        // A repository function extracted above, called as it is; its return value is reported.
        $result = ($scenario['call'])(...($scenario['arguments'] ?? []));
    } else {
        $entry = '\\AutomationRuleFixture\\' . $scenario['entry'];
        $entry(...($scenario['arguments'] ?? []));
    }
    $finish();
}
