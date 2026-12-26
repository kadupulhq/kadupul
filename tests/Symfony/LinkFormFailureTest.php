<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkFormFailure;

use Kadupul\Navigation\Application\Query\LinkAccessDenied;
use Kadupul\Navigation\Domain\LinkConflict;
use Kadupul\Navigation\Infrastructure\Symfony\LinkFormFailure;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

dataset('failures', function (): iterable {
    yield 'anonymous denial' => [new LinkAccessDenied(true), 401, 'Access denied.'];
    yield 'authenticated denial' => [new LinkAccessDenied(false), 403, 'Access denied.'];
    yield 'stale write' => [new LinkConflict('Links changed since you opened this form. Reload before saving.'), 409, 'Links changed since you opened this form. Reload before saving.'];
    yield 'invalid input' => [new \InvalidArgumentException('Invalid link fields.'), 422, 'Invalid link fields.'];
    yield 'write not confirmed' => [new \RuntimeException('internal database failure'), 502, 'Link operation could not be confirmed. Reload before retrying.'];
});

test('expected failures preserve status and translated public messages', function (\RuntimeException|\InvalidArgumentException $error, int $status, string $message): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->expects($this->once())->method('trans')->with($message, [], 'navigation')->willReturn('translated: ' . $message);
    $form = $this->createMock(FormInterface::class);
    if ($error instanceof LinkAccessDenied) {
        $form->expects($this->never())->method('addError');
    } else {
        $form->expects($this->once())->method('addError')->with($this->callback(static fn(FormError $formError): bool => $formError->getMessage() === 'translated: ' . $message))->willReturnSelf();
    }
    $result = (new LinkFormFailure($translator))($error, $form);
    if ($result instanceof Response) {
        expect($result->getStatusCode())->toBe($status)
            ->and($result->getContent())->toBe('translated: ' . $message)
            ->and($result->headers->get('Cache-Control'))->toContain('no-store');
    } else {
        expect($result)->toBe($status);
    }
})->with('failures');

test('french operation failure uses the application catalog', function (): void {
    $translator = new \Symfony\Component\Translation\Translator('fr');
    $translator->addLoader('yaml', new \Symfony\Component\Translation\Loader\YamlFileLoader());
    $translator->addResource('yaml', dirname(__DIR__, 2) . '/config/translations/navigation.fr.yaml', 'fr', 'navigation');
    $form = $this->createMock(FormInterface::class);
    $form->expects($this->once())->method('addError')->with($this->callback(static fn(FormError $error): bool => $error->getMessage() === 'L’opération sur le lien n’a pas été confirmée. Rechargez avant de réessayer.'))->willReturnSelf();
    expect((new LinkFormFailure($translator))(new \RuntimeException('private SQL detail'), $form))->toBe(502);
});
