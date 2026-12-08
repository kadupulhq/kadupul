<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The template and package import pages read an upload only when PHP reports
 * that it arrived whole through this request. The shipped pages and
 * lib/html_utility.php run behind the PHP built-in server and receive a real
 * multipart upload, so is_uploaded_file() answers as it does in production.
 * The libraries each page includes are empty files in the document root, and
 * the functions the pages call from them are defined by the endpoint.
 */

function import_upload_endpoint(): string
{
    return <<<'PHP'
<?php
chdir(__DIR__);
$root = getenv('IMPORT_UPLOAD_ROOT');
$GLOBALS['events'] = array();
register_shutdown_function(function () {
    print json_encode($GLOBALS['events']);
});
require $root . '/include/global_constants.php';
require $root . '/lib/html_utility.php';
class CactiSecureHeaders { public static function getNonceAttribute() { return ''; } }
function read_config_option($name, $force = false)
{
    /* the temporary upload is gone by the time the page reads it */
    if (($_GET['vanish'] ?? '') === '1') {
        foreach ($_FILES as $file) {
            @unlink($file['tmp_name']);
        }
    }

    return '';
}
function is_resource_writable($path) { return true; }
function db_fetch_cell($sql) { return '1'; }
function cacti_log(...$arguments) {}
function raise_message(...$arguments) { $GLOBALS['events'][] = 'message'; }
function html_escape($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function __($text, ...$arguments) { return $arguments ? vsprintf($text, $arguments) : $text; }
function __esc($text, ...$arguments) { return html_escape(__($text, ...$arguments)); }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function die_html_input_error(...$arguments) { throw new RuntimeException('input error'); }
function kill_session_var($name) {}
function get_current_page() { return basename($_SERVER['SCRIPT_NAME']); }
function check_changed($request, $session) { return false; }
function top_header() { $GLOBALS['events'][] = 'header'; }
function bottom_footer() {}
/* templates_import.php: reached only once the upload has been read */
function import_xml_data($xml_data, ...$arguments)
{
    $GLOBALS['events'][] = 'import:' . $xml_data;
    exit;
}
/* package_import.php: reached only once the upload has been accepted */
function get_public_key()
{
    $GLOBALS['events'][] = 'session:' . $_SESSION['sess_import_package'];
    exit;
}
$_SESSION = (($_GET['stale'] ?? '') === '1') ? array('sess_import_package' => 'stale-package') : array();
if (($_GET['page'] ?? '') === 'package') {
    require $root . '/package_import.php';
} else {
    require $root . '/templates_import.php';
}
PHP;
}

/** @return array{0: resource, 1: string, 2: string} */
function import_upload_server(string $root, string $directory, bool $coverage): array
{
    foreach (array('include/auth.php', 'lib/import.php', 'lib/poller.php', 'lib/template.php', 'lib/utility.php', 'lib/xml.php', 'include/vendor/phpdiff/Diff.php', 'include/vendor/phpdiff/Renderer/Html/Inline.php') as $file) {
        if (!is_dir(dirname($directory . '/' . $file))) {
            mkdir(dirname($directory . '/' . $file), 0700, true);
        }
        file_put_contents($directory . '/' . $file, '<?php');
    }
    file_put_contents($directory . '/run.php', import_upload_endpoint());
    $prepend = '<?php' . "\n";
    if ($coverage) {
        $prepend .= 'define("IMPORT_PREVIEW_TEST_COVERAGE", true);define("AUTH_HARDENING_TEST_COVERAGE", true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY", ' . var_export($directory . '/coverage', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
        mkdir($directory . '/coverage', 0700);
    }
    file_put_contents($directory . '/prepend.php', $prepend);
    mkdir($directory . '/uploads', 0700);

    $reservation = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($reservation)->toBeResource();
    $address = stream_socket_get_name($reservation, false);
    fclose($reservation);
    $environment = getenv();
    $environment['IMPORT_UPLOAD_ROOT'] = $root;
    $command = array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'error_reporting=24575',
        '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $directory . '/errors.log', '-d', 'upload_tmp_dir=' . $directory . '/uploads', '-d', 'upload_max_filesize=1K',
        '-d', 'auto_prepend_file=' . $directory . '/prepend.php', '-S', $address, '-t', $directory);
    $server = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('file', $directory . '/server.log', 'a'), 2 => array('file', $directory . '/server.log', 'a')), $pipes, $directory, $environment);
    expect($server)->toBeResource();
    fclose($pipes[0]);
    $deadline = microtime(true) + 5;
    do {
        /* the server reports that it listens once the socket is bound */
        clearstatcache();
        if (str_contains((string) file_get_contents($directory . '/server.log'), ') started')) {
            return array($server, $address, $directory);
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('The built-in server did not start: ' . file_get_contents($directory . '/server.log'));
}

function import_upload_post(string $address, string $query, array $fields, ?string $upload): array
{
    $boundary = 'import-upload-' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $name => $value) {
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
    }
    if ($upload !== null) {
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"import_file\"; filename=\"package.xml\"\r\nContent-Type: application/xml\r\n\r\n" . $upload . "\r\n";
    }
    $body .= '--' . $boundary . "--\r\n";
    $context = stream_context_create(array('http' => array('method' => 'POST', 'header' => 'Content-Type: multipart/form-data; boundary=' . $boundary, 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10)));
    $output = file_get_contents('http://' . $address . '/run.php?' . $query, false, $context);
    expect($output)->toBeString();
    $events = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    foreach (http_get_last_response_headers() as $header) {
        if (stripos($header, 'Location:') === 0) {
            $events[] = $header;
        }
    }

    return $events;
}

test('the shipped import pages read a complete upload and refuse one that is missing or unreadable', function () {
    $root = dirname(__DIR__, 3);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $directory = realpath(sys_get_temp_dir()) . '/import-upload-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $server = null;
    try {
        [$server, $address] = import_upload_server($root, $directory, $coverage !== null);
        $save = array('action' => 'save', 'save_component_import' => '1', 'trust_signer' => 'on');

        expect(import_upload_post($address, 'page=templates', $save, '<cacti></cacti>'))->toBe(array('import:<cacti></cacti>'))
            ->and(import_upload_post($address, 'page=templates', $save, null))->toBe(array('message', 'Location: templates_import.php'))
            ->and(import_upload_post($address, 'page=templates&vanish=1', $save, '<cacti></cacti>'))->toBe(array('message', 'Location: templates_import.php'))
            ->and(import_upload_post($address, 'page=package', $save, '<package></package>'))->toBe(array('session:<package></package>'))
            ->and(import_upload_post($address, 'page=package', $save, null))->toBe(array('Location: package_import.php'));

        $errors = is_file($directory . '/errors.log') ? file_get_contents($directory . '/errors.log') : '';
        expect($errors)->toContain('Failed to open stream')
            ->and(substr_count($errors, 'PHP '))->toBe(1)
            ->and(glob($directory . '/uploads/*'))->toBe(array());

        if ($coverage !== null) {
            $deadline = microtime(true) + 5;
            do {
                $reports = glob($directory . '/coverage/*.coverage');
                if (count($reports) === 5) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            expect($reports)->toHaveCount(5);
            foreach ($reports as $report) {
                $coverage->merge(unserialize(file_get_contents($report)));
            }
        }
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
});

test('a failed upload stops the import pages with an error instead of using an earlier package', function () {
    $root = dirname(__DIR__, 3);
    $directory = realpath(sys_get_temp_dir()) . '/import-upload-failed-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $server = null;
    try {
        [$server, $address] = import_upload_server($root, $directory, false);
        $save = array('action' => 'save', 'save_component_import' => '1', 'trust_signer' => 'on');
        /* larger than upload_max_filesize, so PHP reports the upload as failed */
        $oversized = '<package>' . str_repeat('x', 4096) . '</package>';

        expect(import_upload_post($address, 'page=package&stale=1', $save, $oversized))->toBe(array('message', 'Location: package_import.php'))
            ->and(import_upload_post($address, 'page=templates', $save, $oversized))->toBe(array('message', 'Location: templates_import.php'))
            /* no file chosen at all: the confirmation step keeps using the package held in the session */
            ->and(import_upload_post($address, 'page=package&stale=1', $save, null))->toBe(array('session:stale-package'));
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
});
