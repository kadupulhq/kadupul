<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstallationConfigurationTest extends TestCase
{
    #[DataProvider('readCredentials')]
    public function testItMapsReadOnlyDatabaseCredentials(bool $configured): void
    {
        // PHPUnit prints data-set values on failure, so the password stays out of the provider.
        $source = $configured ? "\$database_read_username = 'kadupul_read';\n\$database_read_password = 'read-secret';\n" : '';
        $username = $configured ? 'kadupul_read' : '';
        $password = $configured ? 'read-secret' : '';
        $directory = sys_get_temp_dir() . '/kadupul-configuration-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        try {
            file_put_contents($directory . '/include/config.php', "<?php\n\$database_username = 'kadupul';\n\$database_password = 'secret';\n" . $source);
            $values = (new InstallationConfiguration($directory))->values();

            self::assertSame($username, $values['read_username']);
            self::assertTrue($values['read_password'] === $password, 'The read-only password was not mapped.');
            self::assertSame('kadupul', $values['username']);
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public static function readCredentials(): iterable
    {
        yield 'configured' => [true];
        yield 'unset' => [false];
    }

    public function testItMapsTrustedProxyAddressesForBrowserAuthentication(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-proxy-configuration-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        try {
            file_put_contents($directory . '/include/config.php', "<?php\n\$proxy_headers = array('HTTP_X_FORWARDED_FOR');\n\$proxy_trusted_addresses = array('192.0.2.10');\n");
            $values = (new InstallationConfiguration($directory))->values();
            self::assertSame(['HTTP_X_FORWARDED_FOR'], $values['proxy_headers']);
            self::assertSame(['192.0.2.10'], $values['proxy_trusted_addresses']);

            file_put_contents($directory . '/include/config.php', "<?php\n");
            $values = (new InstallationConfiguration($directory))->values();
            self::assertSame([], $values['proxy_trusted_addresses']);
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function testVdefRoutesAreAllowedToUseOnlyOnlinePrimaryDatabaseOnCollectors(): void
    {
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
                self::fail('Offline collectors must not silently use local storage for VDEF administration.');
            } catch (\RuntimeException $error) {
                self::assertSame('Online primary configuration is required for collector administration.', $error->getMessage());
            }

            $request->attributes->set('_route', 'unsupported_route');
            try {
                (new InstallationConfiguration($directory, $requests))->values();
                self::fail('Unlisted collector routes must remain refused.');
            } catch (\RuntimeException $error) {
                self::assertSame('The Symfony application requires the primary MySQL installation outside supported online collector administration routes.', $error->getMessage());
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function testSettingsRoutesUseOnlyTheOnlinePrimaryDatabaseOnCollectors(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-settings-configuration-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
        try {
            foreach (['platform_settings', 'platform_settings_tab', 'platform_settings_test_email', 'platform_settings_legacy'] as $route) {
                $requests = new RequestStack();
                $request = Request::create('/settings');
                $request->attributes->set('_route', $route);
                $requests->push($request);
                try {
                    (new InstallationConfiguration($directory, $requests))->values();
                    self::fail('An offline collector must not show or save settings from its local database: ' . $route);
                } catch (\RuntimeException $error) {
                    // Admitted to the online primary, then refused because this collector is offline.
                    self::assertSame('Online primary configuration is required for collector administration.', $error->getMessage(), $route);
                }
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function testCollectorAndReceiverRoutesUseOnlyTheOnlinePrimaryOnCollectors(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-collector-configuration-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
        try {
            foreach ([
                'collection_collectors_legacy', 'collection_collector_edit', 'collection_collector_connection_test', 'collection_collector_timezones', 'collection_collector_action',
                'notification_receivers_legacy', 'notification_receiver_action', 'notification_receiver_notifications', 'notification_receiver_forwarding', 'notification_receiver_logs', 'notification_receiver_log_purge',
                'account_profile', 'account_profile_reset', 'account_profile_logout_everywhere', 'account_profile_legacy',
                'user_domain_create', 'user_domain_edit', 'user_domain_action', 'user_domain_legacy',
                'user_admin_create', 'user_admin_edit', 'user_admin_permissions', 'user_admin_action', 'user_admin_legacy',
                'user_group_create', 'user_group_edit', 'user_group_permissions', 'user_group_action', 'user_group_legacy',
            ] as $route) {
                $requests = new RequestStack();
                $request = Request::create('/');
                $request->attributes->set('_route', $route);
                $requests->push($request);
                try {
                    (new InstallationConfiguration($directory, $requests))->values();
                    self::fail($route . ' used local storage on an offline collector.');
                } catch (\RuntimeException $error) {
                    // Admitted to collector administration, then refused for lacking an online primary.
                    self::assertSame('Online primary configuration is required for collector administration.', $error->getMessage(), $route);
                }
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function testRrdCleanerAndSpikeRemovalRoutesUseTheOnlinePrimaryOnCollectors(): void
    {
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
                    self::fail('An unreachable primary configured ' . $route);
                } catch (\RuntimeException $error) {
                    self::assertSame('Sites administration requires an online collector with a reachable primary.', $error->getMessage(), $route);
                }
                file_put_contents($directory . '/include/config.php', $online . "\$conn_mode = 'offline';\n");
                try {
                    (new InstallationConfiguration($directory, $requests))->values();
                    self::fail('An offline collector served ' . $route);
                } catch (\RuntimeException $error) {
                    self::assertSame('Online primary configuration is required for collector administration.', $error->getMessage());
                }
            }
            // An unlisted route on the same collector is refused before the primary is tried.
            $request->attributes->set('_route', 'unsupported_route');
            file_put_contents($directory . '/include/config.php', $online);
            try {
                (new InstallationConfiguration($directory, $requests))->values();
                self::fail('Unlisted collector routes must remain refused.');
            } catch (\RuntimeException $error) {
                self::assertSame('The Symfony application requires the primary MySQL installation outside supported online collector administration routes.', $error->getMessage());
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
    /** @return iterable<string, array{string}> */
    public static function logLinkHelpRoutes(): iterable
    {
        foreach (\Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber::ROUTES as $route) {
            yield $route => [$route];
        }
    }

    /** clog.php, clog_user.php, link.php and help.php ran on collectors; their routes pass the collector allowlist. */
    #[DataProvider('logLinkHelpRoutes')]
    public function testLogLinkAndHelpRoutesAreServedOnCollectors(string $route): void
    {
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
                self::fail('An offline collector must not silently use local storage.');
            } catch (\RuntimeException $error) {
                // Past the route allowlist; the offline refusal is the next gate.
                self::assertSame('Online primary configuration is required for collector administration.', $error->getMessage());
            }
            $event = new \Symfony\Component\HttpKernel\Event\ExceptionEvent(
                $this->createMock(\Symfony\Component\HttpKernel\HttpKernelInterface::class),
                $request,
                \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
                $error,
            );
            (new \Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber(new \Psr\Log\NullLogger()))->onException($event);
            self::assertSame(503, $event->getResponse()?->getStatusCode());
            self::assertStringNotContainsString('collector', (string) $event->getResponse()->getContent());
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
}
