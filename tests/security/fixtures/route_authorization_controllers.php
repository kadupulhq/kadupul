<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Security\RouteAuthorization\Fixture;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ActionAttributeController
{
    #[IsGranted('KADUPUL_REALM_8')]
    public function list(): Response
    {
        return new Response();
    }

    public function other(): Response
    {
        return new Response();
    }
}

#[IsGranted('KADUPUL_REALM_8')]
final class ClassAttributeController
{
    public function __invoke(): Response
    {
        return new Response();
    }
}

final class CallsController extends AbstractController
{
    public function denies(): Response
    {
        $this->denyAccessUnlessGranted('KADUPUL_REALM_8');

        return new Response();
    }

    public function onlyAsks(): Response
    {
        // A branch on isGranted() is not a declaration that the route is denied.
        return new Response($this->isGranted('KADUPUL_REALM_8') ? 'yes' : 'no');
    }

    public function mentions(): Response
    {
        // $this->denyAccessUnlessGranted('KADUPUL_REALM_8');
        return new Response('denyAccessUnlessGranted()');
    }

    public function elsewhere(): Response
    {
        return new Response();
    }

    public function after(): Response
    {
        if ($this->getParameter('kernel.debug') === true) {
            return new Response();
        }
        $this->denyAccessUnlessGranted('KADUPUL_REALM_8');

        return new Response();
    }

    public function public(): Response
    {
        $this->denyAccessUnlessGranted('PUBLIC_ACCESS');

        return new Response();
    }

    public function onAnother(CallsController $other): Response
    {
        $other->denyAccessUnlessGranted('KADUPUL_REALM_8');

        return new Response();
    }

    public function computed(string $attribute): Response
    {
        $this->denyAccessUnlessGranted($attribute);

        return new Response();
    }

    public function inClosure(): Response
    {
        (fn() => $this->denyAccessUnlessGranted('KADUPUL_REALM_8'))(...);

        return new Response();
    }
}

final class PublicController
{
    #[IsGranted('PUBLIC_ACCESS')]
    public function open(): Response
    {
        return new Response();
    }

    #[IsGranted(new Expression('true'))]
    public function expression(): Response
    {
        return new Response();
    }

    #[IsGranted(attribute: 'KADUPUL_REALM_8')]
    public function named(): Response
    {
        return new Response();
    }
}

final class PlainController
{
    public function denies(): Response
    {
        $this->denyAccessUnlessGranted('KADUPUL_REALM_8');

        return new Response();
    }

    private function denyAccessUnlessGranted(string $attribute): void {}
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class LooksGranted extends IsGranted
{
    public function __construct(string $label)
    {
        parent::__construct('PUBLIC_ACCESS');
    }
}

final class NarrowController
{
    #[IsGranted('KADUPUL_REALM_8', methods: ['POST'])]
    public function postOnly(): Response
    {
        return new Response();
    }

    #[LooksGranted('KADUPUL_REALM_8')]
    public function subclass(): Response
    {
        return new Response();
    }
}

final class OverridingController extends AbstractController
{
    public function denies(): Response
    {
        $this->denyAccessUnlessGranted('KADUPUL_REALM_8');

        return new Response();
    }

    protected function denyAccessUnlessGranted(mixed $attribute, mixed $subject = null, string $message = 'Access Denied.'): void {}
}
