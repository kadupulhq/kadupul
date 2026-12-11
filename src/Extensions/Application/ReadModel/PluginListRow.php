<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\ReadModel;

use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginRecord;

/**
 * One plugin as the list shows it. Texts are message keys with their
 * parameters, translated by the template in the plugins domain.
 */
final readonly class PluginListRow
{
    /**
     * @param array{key: string, parameters: array<string, string>} $status
     * @param array{key: string, parameters: array<string, string>}|null $remoteStatus only on a remote collector
     * @param list<PluginAction> $actions offered as POST buttons, in the order plugins.php linked them
     * @param list<array{key: string, parameters: array<string, string>}> $notices reasons no action is offered
     * @param list<array{text: string, match: bool}> $nameParts the INFO name split where it matches the search
     * @param list<array{text: string, match: bool}> $descriptionParts the description split the same way
     * @param string|null $webpage the author's page when it is an http or https URL
     */
    public function __construct(
        public PluginRecord $record,
        public array $status,
        public ?array $remoteStatus,
        public array $actions,
        public array $notices,
        public array $nameParts,
        public array $descriptionParts,
        public ?string $webpage,
        public string $requires,
        public bool $ordering,
        public bool $moveUp,
        public bool $moveDown,
    ) {}
}
