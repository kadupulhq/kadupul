<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\DataInputFieldDirection;

use Kadupul\DataInput\Application\DataInputMethods;
use Kadupul\DataInput\Application\Port\DataInputAccess;
use Kadupul\DataInput\Application\Port\DataInputGateway;
use Kadupul\DataInput\Infrastructure\Symfony\Controller\DataInputController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

test('submitted hidden direction cannot change the configured direction', function (string $direction, string $forged): void {
    $actor = new Actor(9, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $access = $this->createMock(DataInputAccess::class);
    $access->method('authorize')->willReturn($actor);
    $gateway = $this->createMock(DataInputGateway::class);
    $gateway->expects($this->exactly(2))->method('execute')->willReturnCallback(static function (int $actor, string $action, int $id, array $payload) use ($direction): array {
        if ($action === 'find') {
            return ['method' => ['id' => 3, 'type_id' => 1, 'input_string' => '<x>'], 'fields' => [], 'revision' => str_repeat('a', 64)];
        }
        expect($action)->toBe('field_save')
            ->and($payload['data']['input_output'])->toBe($direction);
        return ['id' => 3, 'partial' => false];
    });
    $form = $this->createMock(FormInterface::class);
    $form->method('isSubmitted')->willReturn(true);
    $form->method('isValid')->willReturn(true);
    $form->method('getExtraData')->willReturn([]);
    $form->method('getData')->willReturn(['name' => 'Fixture', 'data_name' => 'x', 'input_output' => $forged, 'revision' => str_repeat('a', 64)]);
    $forms = $this->createMock(FormFactoryInterface::class);
    $forms->method('create')->willReturn($form);
    $urls = $this->createMock(UrlGeneratorInterface::class);
    $urls->method('generate')->willReturn('/data-inputs/3/edit');
    $response = (new DataInputController())->field(3, 0, Request::create('/data-inputs/3/fields/0?direction=' . $direction, 'POST'), $console, $access, new DataInputMethods($access, $gateway), $forms, $this->createMock(Environment::class), $urls, $this->createMock(TranslatorInterface::class));
    expect($response->getStatusCode())->toBe(303);
})->with('directions');

dataset('directions', function (): iterable {
    yield 'input form' => ['in', 'out'];
    yield 'output form' => ['out', 'in'];
});

dataset('unusable confirmations', function (): array {
    return [
        'a snapshot naming another input' => ['{"5":"x"}', 422, 'Invalid selection.'],
        'a snapshot that is not a map' => ['"3"', 422, 'Invalid selection.'],
        'a snapshot that is not JSON' => ['{', 422, 'Invalid selection.'],
        'no snapshot' => ['', 422, 'Invalid selection.'],
    ];
});

test('a bulk confirmation that does not match the selection never reaches the gateway', function (string $revision, int $status, string $message): void {
    $actions = [];
    $form = submitted(['revision' => $revision === '' ? null : $revision, 'title' => 'copy']);
    $errors = [];
    $form->method('addError')->willReturnCallback(static function (\Symfony\Component\Form\FormError $error) use (&$errors, $form): FormInterface {
        $errors[] = $error->getMessage();
        return $form;
    });
    $response = call(static function (string $action) use (&$actions): array {
        $actions[] = $action;
        return ['selection' => [3 => 'revision-3'], 'names' => ['Fixture']];
    }, $form, static fn(DataInputController $controller, array $services) => $controller->bulk('delete', Request::create('/data-inputs/actions/delete?ids[]=3', 'POST'), ...$services));

    expect($response->getStatusCode())->toBe($status)
        ->and($errors)->toBe([$message])
        ->and($actions)->toBe(['selection']);
})->with('unusable confirmations');

test('an existing field keeps its stored direction whatever the address says', function (): void {
    $form = $this->createMock(FormInterface::class);
    $options = [];
    $response = call(
        static fn(): array => ['method' => ['id' => 3, 'type_id' => 1, 'input_string' => '<x>'], 'fields' => [['id' => 5, 'input_output' => 'out', 'data_name' => 'y']], 'revision' => str_repeat('a', 64)],
        $form,
        static fn(DataInputController $controller, array $services) => $controller->field(3, 5, Request::create('/data-inputs/3/fields/5?direction=in'), ...$services),
        $options
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($options['direction'])->toBe('out');
});

/** @param array<string, mixed> $data */
function submitted(array $data): FormInterface&\PHPUnit\Framework\MockObject\MockObject
{
    $form = test()->createMock(FormInterface::class);
    $form->method('isSubmitted')->willReturn(true);
    $form->method('isValid')->willReturn(true);
    $form->method('getExtraData')->willReturn([]);
    $form->method('getData')->willReturn($data);
    return $form;
}

/**
 * @param \Closure(string): array<string, mixed> $gateway
 * @param \Closure(DataInputController, list<object>): \Symfony\Component\HttpFoundation\Response $invoke
 * @param array<string, mixed> $options receives the options the form was built with
 */
function call(\Closure $gateway, FormInterface $form, \Closure $invoke, array &$options = []): \Symfony\Component\HttpFoundation\Response
{
    $actor = new Actor(9, 'operator');
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $access = test()->createMock(DataInputAccess::class);
    $access->method('authorize')->willReturn($actor);
    $port = test()->createMock(DataInputGateway::class);
    $port->method('execute')->willReturnCallback(static fn(int $id, string $action): array => $gateway($action));
    $forms = test()->createMock(FormFactoryInterface::class);
    $forms->method('create')->willReturnCallback(static function (string $type, mixed $data, array $built) use ($form, &$options): FormInterface {
        $options = $built;
        return $form;
    });
    $translator = test()->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    return $invoke(new DataInputController(), [$console, $access, new DataInputMethods($access, $port), $forms, test()->createMock(Environment::class), test()->createMock(UrlGeneratorInterface::class), $translator]);
}
