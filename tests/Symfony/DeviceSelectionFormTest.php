<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceSelectionForm;

use Kadupul\Inventory\Application\Command\DevicesNotFound;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceSelectionForm;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

test('operation failures preserve status and privacy', function (\Throwable $error, int $expected, bool $response): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(static fn($message) => $message);
    $form = $this->createMock(FormInterface::class);
    $form->expects($response ? $this->never() : $this->once())->method('addError');
    $result = (new DeviceSelectionForm($translator))->failure($error, $form, 'Uncertain operation');
    if ($response) {
        expect($result)->toBeInstanceOf(Response::class)
            ->and($result->getStatusCode())->toBe($expected)
            ->and($result->headers->get('Cache-Control'))->toContain('no-store');
    } else {
        expect($result)->toBe($expected);
    }
})->with('failures');

dataset('failures', function (): iterable {
    yield [new InventoryAccessDenied(true), 401, true];
    yield [new InventoryAccessDenied(false), 403, true];
    yield [new DevicesNotFound(), 404, true];
    yield [new DeviceEditConflict('Changed'), 409, false];
    yield [new \JsonException(), 422, false];
    yield [new \InvalidArgumentException(), 422, false];
    yield [new \RuntimeException(), 502, false];
});
