<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Domain\AccountProfileState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How the profile page reads the worker's answer, in which plugins name the tabs and settings. */
final class AccountProfileStateTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, string>, string}> payload, tabs, current tab */
    public static function tabs(): iterable
    {
        $general = ['general' => 'General'];
        yield 'no tabs' => [[], $general, 'general'];
        yield 'tabs that are no list' => [['tabs' => 'general', 'current_tab' => ['general']], $general, 'general'];
        yield 'no usable tab' => [['tabs' => ['notify' => ['Notifications']], 'current_tab' => 'notify'], $general, 'general'];
        yield 'a tab that is not offered' => [['tabs' => $general + ['notify' => 'Notifications'], 'current_tab' => 'other'], $general + ['notify' => 'Notifications'], 'general'];
        yield 'a plugin tab' => [['tabs' => $general + ['notify' => 7], 'current_tab' => 'notify'], $general + ['notify' => '7'], 'notify'];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $tabs
     */
    #[DataProvider('tabs')]
    public function testTheCurrentTabIsAlwaysOneThatIsOffered(array $payload, array $tabs, string $current): void
    {
        $state = AccountProfileState::fromArray($payload);
        self::assertSame([$tabs, $current], [$state->tabs, $state->currentTab]);
    }

    public function testASettingWithoutANameIsLeftOutAndTheOthersAreCompleted(): void
    {
        $state = AccountProfileState::fromArray(['sections' => [
            'x',
            ['title' => 'No key', 'fields' => [['name' => 'lost']]],
            ['key' => 'empty', 'title' => 'No fields', 'fields' => ['x', ['label' => 'No name'], ['name' => ['x']]]],
            ['key' => 'broken', 'fields' => 'x'],
            ['key' => 'general', 'title' => ['x'], 'fields' => [
                ['name' => 'plain'],
                ['name' => 'theme', 'label' => 'Theme', 'description' => 'Colours', 'kind' => 'select', 'value' => 'dark', 'default' => 'modern', 'user_set' => 1, 'max_length' => '32', 'choices' => ['dark' => 'Dark', 'bad' => ['x'], 3 => 4]],
                ['name' => 'thumbnails', 'kind' => 'checkbox_group', 'items' => ['x', ['label' => 'No name'], ['name' => 'tree'], ['name' => 'list', 'label' => 'List View', 'checked' => true, 'user_set' => true]]],
            ]],
        ]]);

        $field = ['name' => '', 'label' => '', 'description' => '', 'kind' => 'text', 'value' => '', 'default' => '', 'user_set' => false, 'max_length' => 255, 'choices' => [], 'items' => []];
        self::assertSame([['key' => 'general', 'title' => '', 'fields' => [
            ['name' => 'plain'] + $field,
            ['name' => 'theme', 'label' => 'Theme', 'description' => 'Colours', 'kind' => 'select', 'value' => 'dark', 'default' => 'modern', 'user_set' => true, 'max_length' => 32, 'choices' => ['dark' => 'Dark', 3 => '4'], 'items' => []],
            array_replace($field, ['name' => 'thumbnails', 'kind' => 'checkbox_group', 'items' => [
                ['name' => 'tree', 'label' => '', 'checked' => false, 'user_set' => false],
                ['name' => 'list', 'label' => 'List View', 'checked' => true, 'user_set' => true],
            ]]),
        ]]], $state->sections);
    }

    /** What the answer does not say is not granted. */
    public function testAnEmptyAnswerGrantsNothing(): void
    {
        $state = AccountProfileState::fromArray(['plugin_html' => ['x'], 'plugin_csrf_token' => '', 'user_id' => 'x']);
        self::assertSame([0, '', '', ''], [$state->userId, $state->username, $state->fullName, $state->emailAddress]);
        self::assertSame([false, false, false], [$state->canEditGraphSettings, $state->canLogoutEverywhere, $state->isLocalAccount]);
        self::assertSame([[], null, null], [$state->sections, $state->pluginHtml, $state->pluginCsrfToken]);
    }
}
