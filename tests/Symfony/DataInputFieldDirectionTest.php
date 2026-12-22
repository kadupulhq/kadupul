<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\DataInput\Application\DataInputMethods;
use Kadupul\DataInput\Application\Port\DataInputAccess;
use Kadupul\DataInput\Application\Port\DataInputGateway;
use Kadupul\DataInput\Infrastructure\Symfony\Controller\DataInputController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class DataInputFieldDirectionTest extends TestCase
{
    #[DataProvider('directions')]
    public function testSubmittedHiddenDirectionCannotChangeTheConfiguredDirection(string $direction, string $forged): void
    {
        $actor = new Actor(9, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $access = $this->createMock(DataInputAccess::class);
        $access->method('authorize')->willReturn($actor);
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects(self::exactly(2))->method('execute')->willReturnCallback(static function (int $actor, string $action, int $id, array $payload) use ($direction): array {
            if ($action === 'find') {
                return ['method' => ['id' => 3, 'type_id' => 1, 'input_string' => '<x>'], 'fields' => [], 'revision' => str_repeat('a', 64)];
            }
            self::assertSame('field_save', $action);
            self::assertSame($direction, $payload['data']['input_output']);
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
        self::assertSame(303, $response->getStatusCode());
    }

    public static function directions(): iterable
    {
        yield 'input form' => ['in', 'out'];
        yield 'output form' => ['out', 'in'];
    }


    /** @return array<string, array{string, int, string}> */
    public static function unusableConfirmations(): array
    {
        return [
            'a snapshot naming another input' => ['{"5":"x"}', 422, 'Invalid selection.'],
            'a snapshot that is not a map' => ['"3"', 422, 'Invalid selection.'],
            'a snapshot that is not JSON' => ['{', 422, 'Invalid selection.'],
            'no snapshot' => ['', 422, 'Invalid selection.'],
        ];
    }

    #[DataProvider('unusableConfirmations')]
    public function testABulkConfirmationThatDoesNotMatchTheSelectionNeverReachesTheGateway(string $revision, int $status, string $message): void
    {
        $actions = [];
        $form = $this->submitted(['revision' => $revision === '' ? null : $revision, 'title' => 'copy']);
        $errors = [];
        $form->method('addError')->willReturnCallback(static function (\Symfony\Component\Form\FormError $error) use (&$errors, $form): FormInterface {
            $errors[] = $error->getMessage();
            return $form;
        });
        $response = $this->call(static function (string $action) use (&$actions): array {
            $actions[] = $action;
            return ['selection' => [3 => 'revision-3'], 'names' => ['Fixture']];
        }, $form, static fn(DataInputController $controller, array $services) => $controller->bulk('delete', Request::create('/data-inputs/actions/delete?ids[]=3', 'POST'), ...$services));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame([$message], $errors);
        self::assertSame(['selection'], $actions);
    }

    public function testAnExistingFieldKeepsItsStoredDirectionWhateverTheAddressSays(): void
    {
        $form = $this->createMock(FormInterface::class);
        $options = [];
        $response = $this->call(
            static fn(): array => ['method' => ['id' => 3, 'type_id' => 1, 'input_string' => '<x>'], 'fields' => [['id' => 5, 'input_output' => 'out', 'data_name' => 'y']], 'revision' => str_repeat('a', 64)],
            $form,
            static fn(DataInputController $controller, array $services) => $controller->field(3, 5, Request::create('/data-inputs/3/fields/5?direction=in'), ...$services),
            $options
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('out', $options['direction']);
    }

    /** @param array<string, mixed> $data */
    private function submitted(array $data): FormInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        $form = $this->createMock(FormInterface::class);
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
    private function call(\Closure $gateway, FormInterface $form, \Closure $invoke, array &$options = []): \Symfony\Component\HttpFoundation\Response
    {
        $actor = new Actor(9, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $access = $this->createMock(DataInputAccess::class);
        $access->method('authorize')->willReturn($actor);
        $port = $this->createMock(DataInputGateway::class);
        $port->method('execute')->willReturnCallback(static fn(int $id, string $action): array => $gateway($action));
        $forms = $this->createMock(FormFactoryInterface::class);
        $forms->method('create')->willReturnCallback(static function (string $type, mixed $data, array $built) use ($form, &$options): FormInterface {
            $options = $built;
            return $form;
        });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return $invoke(new DataInputController(), [$console, $access, new DataInputMethods($access, $port), $forms, $this->createMock(Environment::class), $this->createMock(UrlGeneratorInterface::class), $translator]);
    }
}
