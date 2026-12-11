<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Router for `php -S`: sets the session and remember-me cookies through the
// legacy helpers and through the Symfony authentication session, so a test can
// read the Set-Cookie headers each stack really sends.
$root = dirname(__DIR__, 2);
require $root . '/include/vendor/autoload.php';

// A proxy that ends TLS gives PHP a plain request; the header stands in for a request that arrived over HTTPS.
if (($_SERVER['HTTP_X_FIXTURE_HTTPS'] ?? '') === 'on') {
    $_SERVER['HTTPS'] = 'on';
}

$config = ['url_path' => '/', 'cookie_options' => [], 'cacti_session_name' => 'Cacti'];
$stack = $_GET['stack'] ?? '';

if ($stack === 'legacy') {
    require $root . '/lib/functions.php';
    cacti_cookie_set('Cacti', 'abc');
    cacti_cookie_session_set(7, 0, 'secret');
} elseif ($stack === 'symfony') {
    $id = str_repeat('a', 32);
    session_id($id);
    $configuration = new class implements \Kadupul\Platform\Contract\LegacyConfiguration {
        public function values(): array
        {
            return ['session_name' => 'Cacti', 'url_path' => '/', 'cookie_domain' => '', 'database_sessions' => false];
        }
    };
    $database = new class implements \Kadupul\Platform\Contract\DatabaseConnection {
        public function get(): \PDO
        {
            throw new LogicException('The cookie publication does not touch the database.');
        }
    };
    (new \Kadupul\IdentityAccess\Infrastructure\Legacy\NativeAuthenticationSession($configuration, $database))
        ->publish($id, \Symfony\Component\HttpFoundation\Request::createFromGlobals());
}
echo 'done';
