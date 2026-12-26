<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceFormFailure;

use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormFailure;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

test('known errors are presented and unknown diagnostics stay private', function (): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn($message) => $message);
    foreach ([[new DeviceEditConflict('Stale device'), 409, 'Stale device'], [new \InvalidArgumentException('Invalid template'), 422, 'Invalid template'], [new \RuntimeException('private database diagnostic'), 502, 'Save outcome is uncertain. Reload the device before retrying.']] as [$error, $status, $message]) {
        $form = $this->createMock(FormInterface::class);
        $form->expects($this->once())->method('addError')->with($this->callback(fn($error) => $error->getMessage() === $message))->willReturnSelf();
        expect((new DeviceFormFailure($translator))->apply($form, $error))->toBe($status);
    }
});

test('denied write preserves authentication status in private response', function (): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturn('Access denied.');
    foreach ([false => 403, true => 401] as $unauthenticated => $status) {
        $form = $this->createMock(FormInterface::class);
        $form->expects($this->never())->method('addError');
        $response = (new DeviceFormFailure($translator))->apply($form, new InventoryAccessDenied((bool) $unauthenticated));
        expect($response)->toBeInstanceOf(Response::class)
            ->and($response->getStatusCode())->toBe($status)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    }
});

test('operation specific status and uncertain message are preserved', function (): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->expects($this->exactly(4))->method('trans')->willReturnCallback(function (string $message, array $parameters, string $domain): string {
        expect($parameters)->toBe([])
            ->and($domain)->toBe('inventory');
        return $message;
    });
    $failures = new DeviceFormFailure($translator);
    foreach ([
        [new \InvalidArgumentException('Refresh validation failed.'), 200, 200, 'Refresh validation failed.'],
        [new \InvalidArgumentException('Validation after earlier failure.'), 502, 502, 'Validation after earlier failure.'],
        [new DeviceEditConflict('Stale revision'), 200, 409, 'Stale revision'],
        [new \RuntimeException('private worker diagnostic'), 200, 502, 'Device operation outcome is uncertain. Check every selected device before retrying.'],
    ] as [$error, $currentStatus, $expectedStatus, $expectedMessage]) {
        $form = $this->createMock(FormInterface::class);
        $form->expects($this->once())->method('addError')->with($this->callback(fn($error) => $error->getMessage() === $expectedMessage))->willReturnSelf();
        expect($failures->apply($form, $error, $currentStatus, 'Device operation outcome is uncertain. Check every selected device before retrying.'))->toBe($expectedStatus);
    }
});
