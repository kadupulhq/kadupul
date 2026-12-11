<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * The outcome of one settings save, with messages already in the user's
 * language, and the tab as stored afterwards for every status but not_found.
 */
final readonly class SettingsSaveResult
{
    public const array STATUSES = ['saved', 'invalid', 'not_found'];
    public const array LEVELS = ['info', 'warning', 'error'];

    /**
     * @param list<array{level: string, text: string}> $messages
     * @param list<string> $invalid request names of the fields to mark
     * @param bool $followup true when the rows were saved but a later step,
     *     such as a plugin hook, did not complete
     */
    public function __construct(
        public string $status,
        public array $messages,
        public array $invalid,
        public bool $followup,
        public ?SettingsPage $page = null,
    ) {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid settings save result.');
        }
    }

    public static function fromArray(mixed $result): self
    {
        if (!is_array($result) || array_keys($result) !== ['status', 'messages', 'invalid', 'followup']
            || !is_string($result['status']) || !is_array($result['messages']) || !array_is_list($result['messages'])
            || !is_array($result['invalid']) || !array_is_list($result['invalid']) || !is_bool($result['followup'])
            || count($result['messages']) > 1000 || count($result['invalid']) > 2000) {
            throw new \InvalidArgumentException('Invalid settings save result.');
        }
        $messages = [];
        foreach ($result['messages'] as $message) {
            if (!is_array($message) || array_keys($message) !== ['level', 'text'] || !in_array($message['level'], self::LEVELS, true)
                || !is_string($message['text'])) {
                throw new \InvalidArgumentException('Invalid settings save result.');
            }
            $messages[] = ['level' => $message['level'], 'text' => $message['text']];
        }
        $invalid = [];
        foreach ($result['invalid'] as $name) {
            $invalid[] = is_string($name) && SettingsField::isName($name) ? $name : throw new \InvalidArgumentException('Invalid settings save result.');
        }

        return new self($result['status'], $messages, $invalid, $result['followup']);
    }

    public function withPage(SettingsPage $page): self
    {
        return new self($this->status, $this->messages, $this->invalid, $this->followup, $page);
    }
}
