<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\DataInput\Application\Port\DataInputAccess;
use Kadupul\DataInput\Infrastructure\Symfony\Controller\LegacyDataInputController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class LegacyDataInputControllerTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function malformedAddresses(): array
    {
        return [
            'an id that is a list' => [['action' => 'edit', 'id' => ['1']]],
            'an id that is not a number' => [['action' => 'edit', 'id' => '1x']],
            'a field without its data input' => [['action' => 'field_edit', 'id' => '4']],
            'a field of data input zero' => [['action' => 'field_remove_confirm', 'id' => '4', 'data_input_id' => '0']],
            'a data input id that is a list' => [['action' => 'field_edit', 'data_input_id' => ['1']]],
        ];
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('malformedAddresses')]
    public function testAMalformedLegacyAddressIsRefusedWithoutARedirect(array $query): void
    {
        $actor = new Actor(9, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $access = $this->createMock(DataInputAccess::class);
        $access->method('authorize')->willReturn($actor);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $response = (new LegacyDataInputController())(Request::create('/data-inputs/legacy', 'GET', $query), $console, $access, $urls, $translator);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Invalid data input request.', $response->getContent());
    }
}
