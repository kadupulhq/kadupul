<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\Automation\Infrastructure\Symfony\AutomationEditSubmission;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/** The outcome contract the automation edit pages share, at each stage a save can stop. */
final class AutomationEditSubmissionTest extends TestCase
{
    private const array MESSAGES = ['unexpected' => 'unexpected!', 'denied' => 'denied!', 'uncertain' => 'uncertain!'];

    public function testAnUnsubmittedFormIsShownAndAConfirmedSaveRedirects(): void
    {
        $never = static fn(array $data): Response => throw new \LogicException('An unsubmitted or invalid form must not be saved.');
        self::assertSame(200, $this->handle(Request::create('/edit'), $never)[0]);

        [$outcome] = $this->handle($this->post(['name' => 'Traffic']), static fn(array $data): Response => new RedirectResponse('/saved/' . $data['name'], 303));
        self::assertInstanceOf(RedirectResponse::class, $outcome);
        self::assertSame('/saved/Traffic', $outcome->getTargetUrl());

        // An extra field is an error on the form, and the form is not saved.
        [$outcome, $form] = $this->handle($this->post(['name' => 'Traffic', 'role' => 'admin']), $never);
        self::assertSame(422, $outcome);
        self::assertSame(['unexpected!'], self::errors($form));
    }

    public function testEachRefusalOfASaveKeepsItsOwnStatusAndMessage(): void
    {
        [$outcome] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new AutomationTemplateAccessDenied());
        self::assertInstanceOf(Response::class, $outcome);
        self::assertSame([403, 'denied!', 'no-store, private'], [$outcome->getStatusCode(), $outcome->getContent(), $outcome->headers->get('Cache-Control')]);
        [$outcome] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new AutomationTemplateAccessDenied(true));
        self::assertInstanceOf(Response::class, $outcome);
        self::assertSame(401, $outcome->getStatusCode());

        // A rejection goes to its field when the form has it, and to the form otherwise.
        [$outcome, $form] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new GraphRuleRejected('Name %n% is taken.', ['%n%' => 'x'], 'name'));
        self::assertSame(422, $outcome);
        self::assertSame([[], ['[Name %n% is taken.|x]']], [self::errors($form), self::errors($form->get('name'))]);
        [, $form] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new GraphRuleRejected('Choose a type.', [], 'graph_type_id'));
        self::assertSame(['[Choose a type.|]'], self::errors($form));

        foreach (['The rule changed since you opened this form.' => 409, 'Graph rule not found.' => 404, 'Invalid selection.' => 422] as $message => $status) {
            [$outcome, $form] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new \InvalidArgumentException($message));
            self::assertSame([$status, ['[' . $message . '|]']], [$outcome, self::errors($form)]);
        }

        // Any other failure leaves the outcome unknown: the page says so and never reports success.
        [$outcome, $form] = $this->handle($this->post(['name' => 'x']), static fn(array $data): Response => throw new \RuntimeException('connection lost'));
        self::assertSame([502, ['uncertain!']], [$outcome, self::errors($form)]);
    }

    public function testLoadingStopsAtTheFirstRefusalAndOtherwiseReturnsTheActorWithWhatWasLoaded(): void
    {
        $messages = ['denied' => 'denied!', 'unavailable' => 'unavailable!'];
        $never = static fn(): never => throw new \LogicException('Nothing is loaded for a refused actor.');
        $console = fn(?Actor $actor): ConsoleAccess => $this->createConfiguredStub(ConsoleAccess::class, ['consoleActor' => $actor]);
        $access = $this->createStub(AutomationTemplateAccess::class);
        $access->method('authorize')->willReturn(new Actor(42, 'operator'));

        $signedOut = AutomationEditSubmission::load($console(null), $access, $messages, $never);
        self::assertInstanceOf(Response::class, $signedOut);
        self::assertSame([401, 'denied!'], [$signedOut->getStatusCode(), $signedOut->getContent()]);

        foreach ([[false, 403], [true, 401]] as [$unauthenticated, $status]) {
            $refusing = $this->createStub(AutomationTemplateAccess::class);
            $refusing->method('authorize')->willThrowException(new AutomationTemplateAccessDenied($unauthenticated));
            $refused = AutomationEditSubmission::load($console(new Actor(42, 'operator')), $refusing, $messages, $never);
            self::assertInstanceOf(Response::class, $refused);
            self::assertSame([$status, 'denied!'], [$refused->getStatusCode(), $refused->getContent()]);
        }

        // A store that rechecks the actor refuses the same way as the access check.
        $revoked = AutomationEditSubmission::load($console(new Actor(42, 'operator')), $access, $messages, static fn(): never => throw new AutomationTemplateAccessDenied());
        self::assertInstanceOf(Response::class, $revoked);
        self::assertSame([403, 'denied!'], [$revoked->getStatusCode(), $revoked->getContent()]);

        $failed = AutomationEditSubmission::load($console(new Actor(42, 'operator')), $access, $messages, static fn(): never => throw new \RuntimeException('connection lost'));
        self::assertInstanceOf(Response::class, $failed);
        self::assertSame([502, 'unavailable!', 'no-store, private'], [$failed->getStatusCode(), $failed->getContent(), $failed->headers->get('Cache-Control')]);

        self::assertSame([42, ['rule' => 7]], AutomationEditSubmission::load($console(new Actor(42, 'operator')), $access, $messages, static fn(): array => ['rule' => 7]));
    }

    public function testThePageRendersItsFormAndSavedFlagAndHeadGetsNoBody(): void
    {
        $twig = new Environment(new ArrayLoader(['edit.html.twig' => '{{ rule }}|{{ saved ? "saved" : "open" }}|{{ form.vars.name }}']));
        [, $form] = $this->handle(Request::create('/edit'), static fn(array $data): Response => new Response());

        $shown = AutomationEditSubmission::page(Request::create('/edit', 'GET', ['saved' => '1']), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 200);
        self::assertSame([200, 'Traffic|saved|rule', 'no-store, private'], [$shown->getStatusCode(), $shown->getContent(), $shown->headers->get('Cache-Control')]);
        // An array for the flag is not the flag.
        self::assertSame('Traffic|open|rule', AutomationEditSubmission::page(Request::create('/edit', 'GET', ['saved' => ['1']]), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 200)->getContent());

        $head = AutomationEditSubmission::page(Request::create('/edit', 'HEAD'), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 422);
        self::assertSame([422, ''], [$head->getStatusCode(), $head->getContent()]);
    }

    public function testAFormWithoutArrayDataIsRefused(): void
    {
        $form = $this->createMock(FormInterface::class);
        $form->method('getData')->willReturn(null);
        $this->expectException(\UnexpectedValueException::class);
        AutomationEditSubmission::data($form);
    }

    /**
     * @param callable(array<string, mixed>): Response $save
     * @return array{Response|int, FormInterface<mixed>}
     */
    private function handle(Request $request, callable $save): array
    {
        $form = Forms::createFormFactoryBuilder()->addExtension(new HttpFoundationExtension())->getFormFactory()
            ->createNamedBuilder('rule', FormType::class, ['name' => ''])->add('name', TextType::class)->getForm();
        $translate = static fn(string $message, array $parameters): string => '[' . $message . '|' . implode(',', $parameters) . ']';

        return [AutomationEditSubmission::handle($request, $form, $translate, self::MESSAGES, $save), $form];
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): Request
    {
        return Request::create('/edit', 'POST', ['rule' => $fields]);
    }

    /**
     * @param FormInterface<mixed> $form
     * @return list<string>
     */
    private static function errors(FormInterface $form): array
    {
        $messages = [];
        foreach ($form->getErrors() as $error) {
            $messages[] = $error->getMessage();
        }

        return $messages;
    }
}
