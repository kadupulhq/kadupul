<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bulk-action confirmation pages of the User and User Group administration
 * draw their input controls with form_text_box() and form_dropdown(), which
 * write their own markup and return nothing. A private copy of each shipped
 * page runs beside stand-in libraries whose controls write a recognisable
 * element, and the test checks that each control appears exactly once, in its
 * labelled row, with nothing printed in its place.
 */
final class BulkActionFormControlsTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    /** @return list<string> the form control names in the order the page drew them */
    private function controls(string $page, array $post): array
    {
        $root = dirname(__DIR__, 4);
        $dir = realpath(sys_get_temp_dir()) . '/bulk-action-' . bin2hex(random_bytes(8));
        foreach (['', '/include', '/lib', '/src', '/src/IdentityAccess', '/src/IdentityAccess/Infrastructure', '/src/IdentityAccess/Infrastructure/Legacy'] as $suffix) {
            self::assertTrue(mkdir($dir . $suffix, 0700));
        }
        copy($root . '/' . $page, $dir . '/' . $page);
        $legacy = $dir . '/src/IdentityAccess/Infrastructure/Legacy';
        file_put_contents($legacy . '/PermissionMutation.php', '<?php ');
        file_put_contents($legacy . '/PermissionAssociations.php', '<?php namespace Kadupul\IdentityAccess\Infrastructure\Legacy; final class PermissionAssociations { public static function apply(bool $group, array $keys): ?string { return null; } }');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $prelude = $coverage === null ? '' : 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/' . $page, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/' . $page, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
        file_put_contents($dir . '/include/auth.php', '<?php ' . $prelude
            . '$_POST = json_decode(getenv("BULK_ACTION_POST"), true); $_REQUEST = $_POST; $auth_realms = array(0 => "Local", 2 => "Web"); $user_auth_realms = $auth_realms;'
            . 'function cacti_require_post_actions($actions) {} function cacti_require_post_request() {} function set_default_action() {}'
            . 'function isset_request_var($name) { return isset($_REQUEST[$name]); }'
            . 'function get_request_var($name) { return $_REQUEST[$name] ?? ""; } function get_nfilter_request_var($name, $default = "") { return $_REQUEST[$name] ?? $default; }'
            . 'function get_filter_request_var($name) { return $_REQUEST[$name] ?? ""; } function input_validate_input_number($value) {}'
            . 'function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; } function cacti_count($value) { return count($value); }'
            . 'function __($text, ...$values) { return $values ? vsprintf($text, $values) : $text; } function __esc($text, ...$values) { return __($text, ...$values); }'
            . 'function __n($singular, $plural, $count) { return $count === 1 ? $singular : $plural; }'
            . 'function html_escape($value) { return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8"); } function escape_page_action($actions, $key) { return $actions[$key] ?? ""; }'
            . 'function db_fetch_cell_prepared($sql, $params = array()) { return "fixture"; } function raise_message($id) {} function api_plugin_hook_function($name, $value = "") { return $value; }'
            . 'function db_fetch_assoc($sql) { return array(array("id" => 1, "username" => "template")); }'
            . 'function top_header() {} function bottom_footer() {} function form_start($action) { echo "<form>"; } function form_end() { echo "</form>"; }'
            . 'function html_start_box(...$arguments) { echo "<table>"; } function html_end_box() { echo "</table>"; }'
            . 'function form_text_box($name, $value, $default, $length) { echo "<input type=\"text\" name=\"$name\">"; }'
            . 'function form_dropdown($name, $items, $label, $id, $value, $none, $default) { echo "<select name=\"$name\"></select>"; }');
        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/' . $page],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $dir,
                array_merge(getenv(), ['BULK_ACTION_POST' => json_encode($post, JSON_THROW_ON_ERROR)]),
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $error);
            if ($coverage !== null) {
                $reports = glob($dir . '/*.coverage');
                self::assertCount(1, $reports);
                $coverage->merge(unserialize(file_get_contents($reports[0])));
            }
        } finally {
            $remove = static function (string $path) use (&$remove): void {
                if (is_dir($path) && !is_link($path)) {
                    array_map($remove, glob($path . '/{,.}[!.]*', GLOB_BRACE) ?: []);
                    rmdir($path);
                } elseif (file_exists($path) || is_link($path)) {
                    unlink($path);
                }
            };
            $remove($dir);
        }
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($output, LIBXML_NOERROR | LIBXML_NONET));
        $names = [];
        foreach ((new DOMXPath($document))->query('//input[@type="text"]|//select') as $control) {
            // Each control sits in its labelled paragraph.
            self::assertSame('p', $control->parentNode->nodeName, $output);
            $names[] = $control->getAttribute('name');
        }

        return $names;
    }

    #[DataProvider('pages')]
    public function testEachConfirmationDrawsItsControlsOnceInTheLabelledRow(string $page, array $post, array $expected): void
    {
        self::assertSame($expected, $this->controls($page, $post));
    }

    public static function pages(): array
    {
        return [
            'user copy' => ['lib/user_admin.php', ['action' => 'actions', 'drp_action' => '2', 'chk_7' => 'on'], ['new_username', 'new_fullname', 'new_realm']],
            'user batch copy' => ['lib/user_admin.php', ['action' => 'actions', 'drp_action' => '5', 'chk_7' => 'on'], ['template_user']],
            'group copy' => ['lib/user_group_admin.php', ['action' => 'actions', 'drp_action' => '2', 'chk_3' => 'on'], ['group_prefix']],
        ];
    }
}
