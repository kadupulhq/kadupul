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
use Symfony\Component\Process\Process;

require_once __DIR__ . '/AdministratorNotificationFixture.php';

pest()->extend(AdministratorNotificationFixture::class);

dataset('suppression', AdministratorNotificationFixture::suppression(...));

dataset('compatibility', AdministratorNotificationFixture::compatibility(...));

test('suppressed notifications never attempt delivery', function (int $id, bool $enabled, ?AdministratorRecipient $recipient, AdministratorNotificationStatus $expected, bool $lookup): void {
    $preferences = $this->createMock(AdministratorNotificationPreferences::class);
    $preferences->expects(self::once())->method('policy')->willReturn(new AdministratorNotificationPolicy($id, $enabled));
    $recipients = $this->createMock(AdministratorRecipients::class);
    $recipients->expects($lookup ? self::once() : self::never())->method('find')->with($id)->willReturn($recipient);
    $delivery = $this->createMock(AdministrativeMailDelivery::class);
    $delivery->expects(self::never())->method('send');
    expect((new NotifyAdministrator($preferences, $recipients, $delivery))('Warning', '<b>Body</b>'))->toBe($expected);
})->with('suppression');

test('delivery failure is not retried', function (): void {
    $preferences = $this->createMock(AdministratorNotificationPreferences::class);
    $preferences->method('policy')->willReturn(new AdministratorNotificationPolicy(7, true));
    $recipient = new AdministratorRecipient('admin@example.test', 'Admin');
    $recipients = $this->createMock(AdministratorRecipients::class);
    $recipients->expects(self::once())->method('find')->with(7)->willReturn($recipient);
    $delivery = $this->createMock(AdministrativeMailDelivery::class);
    $delivery->expects(self::once())->method('send')->with($recipient, 'Warning', '<b>Body</b>')->willThrowException(new MailDeliveryFailed());
    $this->expectException(MailDeliveryFailed::class);
    (new NotifyAdministrator($preferences, $recipients, $delivery))('Warning', '<b>Body</b>');
});

test('legacy bridge preserves preferences and compatibility', function (array $settings, array $fixture, bool $legacy, ?string $warning): void {
    \Kadupul\Tests\isolated(function () use ($settings, $fixture, $legacy, $warning): void {
        $GLOBALS['fixture'] = self::fixture($settings, $fixture);
        $GLOBALS['evidence'] = ['logs' => [], 'recipients' => [], 'legacy' => []];
        $_SERVER['APP_ENV'] = 'test';
        $_SERVER['APP_DEBUG'] = '1';
        require __DIR__ . '/admin_notification_functions.php';
        require dirname(__DIR__, 2) . '/include/admin_notifications.php';
        \kadupul_notify_administrator($fixture['subject'] ?? 'Administrative warning', $fixture['body'] ?? '<strong>Storage needs attention.</strong>');
        $result = $GLOBALS['evidence'];
        expect($result['legacy'])->toHaveCount($legacy ? 1 : 0);
        expect($result['logs'])->toHaveCount($warning === null ? 0 : 1);
        if ($warning !== null) {
            expect($result['logs'][0][0])->toContain($warning);
            expect($result['logs'][0][1])->toBeFalse();
            expect($result['logs'][0][2])->toBe('SYSTEM');
            self::assertStringNotContainsString('private-', json_encode($result['logs']));
        }
        if (isset($settings['notify_admin']) || ($settings['admin_user'] ?? '') === '0') {
            expect($result['recipients'])->toBe([]);
        } else {
            expect($result['recipients'])->toBe([[7]]);
        }
        if ($legacy) {
            expect($result['legacy'][0][0])->toBe('"' . ($fixture['recipient']['full_name'] ?? 'Primary Admin') . '" <admin@example.test>');
            $sender = $settings['settings_from_name'] ?? 'Kadupul diagnostic';
            expect($result['legacy'][0][1])->toBe($sender === '' ? 'sender@example.test' : $sender . ' <sender@example.test>');
            expect($result['legacy'][0][2])->toBe($fixture['subject'] ?? 'Administrative warning');
            expect($result['legacy'][0][3])->toBe($fixture['body'] ?? '<strong>Storage needs attention.</strong>');
            expect(array_slice($result['legacy'][0], 4))->toBe(['', '', true]);
        }
    });
})->with('compatibility');

test('production legacy notification does not require application secret', function (): void {
    $client = new Process([PHP_BINARY, __DIR__ . '/admin_notification_client.php'], dirname(__DIR__, 2), ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => false]);
    $client->setInput(json_encode(self::fixture(['settings_how' => '0'], []), JSON_THROW_ON_ERROR));
    expect($client->run())->toBe(0, $client->getErrorOutput());
    $result = json_decode($client->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($result['legacy'])->toHaveCount(1);
    expect($result['logs'])->toBe([]);
});
