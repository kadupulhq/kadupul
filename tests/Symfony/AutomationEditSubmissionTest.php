<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\Automation\Infrastructure\Symfony\AutomationEditSubmission;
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

    public function testRespondingSendsTheSaveRedirectOrShowsThePageWithTheOutcomeStatus(): void
    {
        $twig = new Environment(new ArrayLoader(['edit.html.twig' => '{{ rule }}|{{ form.vars.valid ? "valid" : "invalid" }}']));
        $page = ['template' => 'edit.html.twig', 'context' => ['rule' => 'Traffic']];
        $form = fn(): FormInterface => $this->handle(Request::create('/edit'), static fn(array $data): Response => new Response())[1];
        $translate = static fn(string $message, array $parameters): string => $message;

        $saved = AutomationEditSubmission::respond($this->post(['name' => 'x']), $twig, $page, $form(), $translate, self::MESSAGES, static fn(array $data): Response => new RedirectResponse('/edit/7', 303));
        self::assertSame([303, '/edit/7'], [$saved->getStatusCode(), $saved->headers->get('Location')]);

        $shown = AutomationEditSubmission::respond(Request::create('/edit'), $twig, $page, $form(), $translate, self::MESSAGES, static fn(array $data): never => throw new \LogicException('Nothing was submitted.'));
        self::assertSame([200, 'Traffic|valid'], [$shown->getStatusCode(), $shown->getContent()]);

        $stale = AutomationEditSubmission::respond($this->post(['name' => 'x']), $twig, $page, $form(), $translate, self::MESSAGES, static fn(array $data): never => throw new \InvalidArgumentException('The rule changed since you opened this form.'));
        self::assertSame([409, 'Traffic|invalid'], [$stale->getStatusCode(), $stale->getContent()]);
    }

    public function testARevisionIsAbsentForANewRecordAndNeverMatchesWhenTheFieldIsMissing(): void
    {
        self::assertNull(AutomationEditSubmission::revision(['revision' => 'abc'], false));
        self::assertSame('abc', AutomationEditSubmission::revision(['revision' => 'abc'], true));
        self::assertSame('', AutomationEditSubmission::revision([], true));
        self::assertSame('', AutomationEditSubmission::revision(['revision' => ['abc']], true));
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
