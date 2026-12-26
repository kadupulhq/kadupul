<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Alerting\Application\Command\NotifyAdministrator;
use Kadupul\Alerting\Application\MailDeliveryFailed;
use Kadupul\Alerting\Application\Port\AdministrativeMailDelivery;
use Kadupul\Alerting\Application\Port\AdministratorNotificationPreferences;
use Kadupul\Alerting\Application\Port\AdministratorRecipients;
use Kadupul\Alerting\Domain\AdministratorNotificationPolicy;
use Kadupul\Alerting\Domain\AdministratorNotificationStatus;
use Kadupul\Alerting\Domain\AdministratorRecipient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

abstract class AdministratorNotificationFixture extends TestCase
{
    public static function suppression(): iterable
    {
        yield 'unset takes priority' => [0, false, null, AdministratorNotificationStatus::NotConfigured, false];
        yield 'disabled' => [1, false, null, AdministratorNotificationStatus::Disabled, false];
        yield 'unknown account' => [1, true, null, AdministratorNotificationStatus::InvalidAccount, true];
        yield 'empty address' => [1, true, new AdministratorRecipient('', 'Admin'), AdministratorNotificationStatus::MissingAddress, true];
    }

    public static function compatibility(): iterable
    {
        yield 'zero username retains legacy authentication' => [['settings_smtp_username' => '0', 'settings_how' => '2'], [], true, null];
        yield 'port zero' => [['settings_smtp_port' => '0'], [], true, null];
        yield 'port above range' => [['settings_smtp_port' => '65536'], [], true, null];
        yield 'port integer overflow' => [['settings_smtp_port' => '999999999999999999999999'], [], true, null];
        yield 'malformed port' => [['settings_smtp_port' => '25x'], [], true, null];
        yield 'sender name with newline' => [['settings_from_name' => "Primary\nSender"], [], true, null];
        yield 'recipient name with newline' => [[], ['recipient' => ['email_address' => 'admin@example.test', 'full_name' => "Primary\nAdmin"]], true, null];
        yield 'native mail' => [['settings_how' => '0'], [], true, null];
        yield 'implicit sender name lookup' => [['settings_from_name' => ''], [], true, null];
        yield 'sendmail' => [['settings_how' => '1'], [], true, null];
        yield 'failover hosts' => [['settings_smtp_host' => 'first.example;second.example'], [], true, null];
        yield 'host with protocol' => [['settings_smtp_host' => 'tls://smtp.example:587'], [], true, null];
        yield 'legacy subject substitution' => [[], ['subject' => 'Warning |date_time|'], true, null];
        yield 'legacy body substitution' => [[], ['body' => '<SUBJECT>'], true, null];
        yield 'disabled' => [['notify_admin' => ''], [], false, 'notifications disabled'];
        yield 'no admin' => [['admin_user' => '0'], [], false, 'account not set'];
        yield 'unknown admin' => [[], ['recipient' => []], false, 'invalid user'];
        yield 'missing email' => [[], ['recipient' => ['email_address' => '', 'full_name' => 'Admin']], false, 'does not have an email'];
        yield 'lookup failure' => [[], ['lookup_error' => true], false, 'could not be confirmed'];
        yield 'legacy failure' => [['settings_how' => '0'], ['legacy_error' => 'private-smtp-secret'], true, 'could not be confirmed'];
        // Nothing listens on loopback port 1: the SMTP attempt fails and must not fall back to the legacy mailer.
        yield 'refused SMTP connection' => [['settings_smtp_port' => '1'], [], false, 'could not be confirmed'];
    }

    public static function bridge(array $settings, array $fixture = []): array
    {
        $client = new Process([PHP_BINARY, __DIR__ . '/admin_notification_client.php'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1']);
        $client->setTimeout(15);
        $client->setInput(json_encode(self::fixture($settings, $fixture), JSON_THROW_ON_ERROR));
        self::assertSame(0, $client->run(), $client->getErrorOutput());

        return json_decode($client->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    protected static function fixture(array $settings, array $fixture): array
    {
        return array_replace([
            'settings' => array_replace([
                'admin_user' => '7', 'notify_admin' => 'on', 'settings_how' => '2',
                'settings_from_email' => 'sender@example.test', 'settings_from_name' => 'Kadupul diagnostic',
                'settings_smtp_host' => '127.0.0.1', 'settings_smtp_port' => '25', 'settings_smtp_timeout' => '2',
                'settings_smtp_secure' => 'none',
            ], $settings),
            'recipient' => ['email_address' => 'admin@example.test', 'full_name' => 'Primary Admin'],
        ], $fixture);
    }
}
