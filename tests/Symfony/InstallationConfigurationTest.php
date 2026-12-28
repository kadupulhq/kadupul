<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallationConfiguration;

use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

test('it maps read only database credentials', function (bool $configured): void {
    // PHPUnit prints data-set values on failure, so the password stays out of the provider.
    $source = $configured ? "\$database_read_username = 'kadupul_read';\n\$database_read_password = 'read-secret';\n" : '';
    $username = $configured ? 'kadupul_read' : '';
    $password = $configured ? 'read-secret' : '';
    $directory = sys_get_temp_dir() . '/kadupul-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    try {
        file_put_contents($directory . '/include/config.php', "<?php\n\$database_username = 'kadupul';\n\$database_password = 'secret';\n" . $source);
        $values = (new InstallationConfiguration($directory))->values();

        expect($values['read_username'])->toBe($username)
            ->and($values['read_password'] === $password)->toBeTrue('The read-only password was not mapped.')
            ->and($values['username'])->toBe('kadupul');
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
})->with('read credentials');

dataset('read credentials', function (): iterable {
    yield 'configured' => [true];
    yield 'unset' => [false];
});

test('it maps trusted proxy addresses for browser authentication', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-proxy-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    try {
        file_put_contents($directory . '/include/config.php', "<?php\n\$proxy_headers = array('HTTP_X_FORWARDED_FOR');\n\$proxy_trusted_addresses = array('192.0.2.10');\n");
        $values = (new InstallationConfiguration($directory))->values();
        expect($values['proxy_headers'])->toBe(['HTTP_X_FORWARDED_FOR'])
            ->and($values['proxy_trusted_addresses'])->toBe(['192.0.2.10']);

        file_put_contents($directory . '/include/config.php', "<?php\n");
        $values = (new InstallationConfiguration($directory))->values();
        expect($values['proxy_trusted_addresses'])->toBe([]);
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('vdef routes are allowed to use only online primary database on collectors', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-vdef-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
    try {
        $requests = new RequestStack();
        $request = Request::create('/graph-definitions/vdefs');
        $request->attributes->set('_route', 'graph_vdefs');
        $requests->push($request);
        try {
            (new InstallationConfiguration($directory, $requests))->values();
            $this->fail('Offline collectors must not silently use local storage for VDEF administration.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.');
        }

        $request->attributes->set('_route', 'unsupported_route');
        expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('The Symfony application requires the primary MySQL installation outside supported online collector administration routes.');
        }, message: 'Unlisted collector routes must remain refused.');
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('settings routes use only the online primary database on collectors', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-settings-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
    try {
        foreach (['platform_settings', 'platform_settings_tab', 'platform_settings_test_email', 'platform_settings_legacy'] as $route) {
            $requests = new RequestStack();
            $request = Request::create('/settings');
            $request->attributes->set('_route', $route);
            $requests->push($request);
            expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error) use (&$route): void {
                // Admitted to the online primary, then refused because this collector is offline.
                expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.', $route);
            }, message: 'An offline collector must not show or save settings from its local database: ' . $route);
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('collector and receiver routes use only the online primary on collectors', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-collector-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
    try {
        foreach ([
            'collection_collectors_legacy', 'collection_collector_edit', 'collection_collector_connection_test', 'collection_collector_timezones', 'collection_collector_action',
            'notification_receivers_legacy', 'notification_receiver_action', 'notification_receiver_notifications', 'notification_receiver_forwarding', 'notification_receiver_logs', 'notification_receiver_log_purge',
            'account_profile', 'account_profile_reset', 'account_profile_logout_everywhere', 'account_profile_legacy', 'account_api_tokens', 'account_api_token_revoke',
            'user_domain_create', 'user_domain_edit', 'user_domain_action', 'user_domain_legacy',
            'user_admin_create', 'user_admin_edit', 'user_admin_permissions', 'user_admin_action', 'user_admin_legacy',
            'user_group_create', 'user_group_edit', 'user_group_permissions', 'user_group_action', 'user_group_legacy',
        ] as $route) {
            $requests = new RequestStack();
            $request = Request::create('/');
            $request->attributes->set('_route', $route);
            $requests->push($request);
            expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error) use (&$route): void {
                // Admitted to collector administration, then refused for lacking an online primary.
                expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.', $route);
            }, message: $route . ' used local storage on an offline collector.');
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('rrd cleaner and spike removal routes use the online primary on collectors', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-rrd-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    $online = "<?php\n\$poller_id = 2;\n\$database_default = 'cacti';\n\$rdatabase_hostname = 'primary-db';\n\$rdatabase_default = 'cacti';\n\$rdatabase_username = 'primary';\n\$rdatabase_password = 'primary';\n";
    try {
        $requests = new RequestStack();
        $request = Request::create('/utilities/rrd-cleaner');
        $requests->push($request);
        foreach (['platform_rrd_cleaner', 'platform_rrd_cleaner_action', 'platform_rrd_cleaner_rescan', 'platform_rrd_cleaner_legacy', 'graphing_spike_removal', 'graphing_spike_removal_legacy'] as $route) {
            $request->attributes->set('_route', $route);
            // Admitted: the route reaches the primary verification, which no database answers here.
            file_put_contents($directory . '/include/config.php', $online);
            try {
                (new InstallationConfiguration($directory, $requests))->values();
                $this->fail('An unreachable primary configured ' . $route);
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toBe('Sites administration requires an online collector with a reachable primary.', $route);
            }
            file_put_contents($directory . '/include/config.php', $online . "\$conn_mode = 'offline';\n");
            try {
                (new InstallationConfiguration($directory, $requests))->values();
                $this->fail('An offline collector served ' . $route);
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.');
            }
        }
        // An unlisted route on the same collector is refused before the primary is tried.
        $request->attributes->set('_route', 'unsupported_route');
        file_put_contents($directory . '/include/config.php', $online);
        expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('The Symfony application requires the primary MySQL installation outside supported online collector administration routes.');
        }, message: 'Unlisted collector routes must remain refused.');
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

dataset('log link help routes', function (): iterable {
    foreach (\Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber::ROUTES as $route) {
        yield $route => [$route];
    }
});

// clog.php, clog_user.php, link.php and help.php ran on collectors; their routes pass the collector allowlist.
test('log link and help routes are served on collectors', function (string $route): void {
    $directory = sys_get_temp_dir() . '/kadupul-log-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
    try {
        $requests = new RequestStack();
        $request = Request::create('/logs');
        $request->attributes->set('_route', $route);
        $requests->push($request);
        try {
            (new InstallationConfiguration($directory, $requests))->values();
            $this->fail('An offline collector must not silently use local storage.');
        } catch (\RuntimeException $error) {
            // Past the route allowlist; the offline refusal is the next gate.
            expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.');
        }
        $event = new \Symfony\Component\HttpKernel\Event\ExceptionEvent(
            $this->createMock(\Symfony\Component\HttpKernel\HttpKernelInterface::class),
            $request,
            \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
            $error,
        );
        (new \Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber(new \Psr\Log\NullLogger()))->onException($event);
        expect($event->getResponse()?->getStatusCode())->toBe(503)
            ->and((string) $event->getResponse()->getContent())->not->toContain('collector');
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
})->with('log link help routes');
