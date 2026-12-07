<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Controller;

use Kadupul\Reporting\Application\Port\ReportEngine;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportNameTooLong;
use Kadupul\Reporting\Domain\ReportOperation;
use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Symfony\Form\ReportActionType;
use Kadupul\Reporting\Infrastructure\Symfony\ReportGate;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The list's bulk actions: GET confirms the reports the actor may manage, and
 * only a POST with the CSRF token changes or sends them.
 */
final readonly class ReportActionController
{
    private const int MAX_SELECTION = 1000;

    #[Route('/reports/{scope}/action/{operation}', name: 'reporting_report_action', requirements: ['scope' => 'admin|user', 'operation' => 'send|duplicate|enable|disable|delete|own'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(ReportScope $scope, ReportOperation $operation, Request $request, ReportGate $gate, ReportStore $store, ReportEngine $engine, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($operation->requiresAdministrator() && !$gate->administers()) {
            return $gate->refuse(403, 'Access denied.');
        }
        $form = $forms->create(ReportActionType::class, null, ['duplicate' => $operation === ReportOperation::Duplicate, 'action' => $urls->generate('reporting_report_action', ['scope' => $scope->value, 'operation' => $operation->value])]);
        $list = $urls->generate($scope->listRoute());
        if ($request->isMethod('POST')) {
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $gate->refuse(400, 'The form was not submitted. Reload before retrying.');
            }
            /** @var array{selection: string, name_format?: string} $data */
            $data = $form->getData();
            $selected = explode(',', $data['selection']);
            if (count($selected) > self::MAX_SELECTION) {
                return $gate->refuse(400, 'Invalid report selection.');
            }
            $ids = $gate->manageable(array_values(array_unique(array_map(static fn(string $id): int => (int) $id, $selected))));
            if ($ids === []) {
                return $gate->refuse(403, 'Access denied.');
            }
            try {
                if ($operation === ReportOperation::Send) {
                    return new Response($request->isMethod('HEAD') ? '' : $twig->render('reporting/sent.html.twig', [
                        'scope' => $scope, 'results' => $engine->send($scope, $actor->id, $ids), 'names' => $store->names($ids), 'return' => $list,
                    ]), 200, ReportGate::HEADERS);
                }
                $store->apply($operation, $ids, $actor->id, $data['name_format'] ?? '');
            } catch (ReportNameTooLong) {
                // The validator's own message, so every locale already translates it.
                $form->get('name_format')->addError(new FormError($translator->trans((new Length(max: ReportNameTooLong::LIMIT))->maxMessage, ['{{ limit }}' => ReportNameTooLong::LIMIT, '%count%' => ReportNameTooLong::LIMIT], 'validators')));
                try {
                    $names = $store->names($ids);
                } catch (\Throwable) {
                    return $gate->refuse(502, 'Unable to load this list. Reload before retrying.');
                }
                return new Response($request->isMethod('HEAD') ? '' : $twig->render('reporting/action.html.twig', [
                    'scope' => $scope, 'operation' => $operation, 'names' => $names, 'form' => $form->createView(), 'return' => $list,
                ]), 422, ReportGate::HEADERS);
            } catch (\Throwable) {
                return $gate->refuse(502, 'Save outcome is uncertain. Reload before retrying.');
            }
            return new RedirectResponse($urls->generate($scope->listRoute(), ['done' => $operation->value]), 303, ReportGate::HEADERS);
        }
        $query = $request->query->all();
        // The list submits its chosen action as a field, so it works without scripts.
        $chosen = is_string($query['operation'] ?? null) ? ReportOperation::tryFrom($query['operation']) : null;
        if ($chosen !== null && $chosen !== $operation) {
            return new RedirectResponse($urls->generate('reporting_report_action', ['scope' => $scope->value, 'operation' => $chosen->value, 'ids' => $query['ids'] ?? []]), 302, ReportGate::HEADERS);
        }
        $raw = $query['ids'] ?? null;
        $selected = [];
        foreach (is_array($raw) && array_is_list($raw) && count($raw) <= self::MAX_SELECTION ? $raw : [] as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1) {
                return $gate->refuse(400, 'Invalid report selection.');
            }
            $selected[] = (int) $id;
        }
        if ($selected === []) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        try {
            $ids = $gate->manageable(array_values(array_unique($selected)));
            $names = $store->names($ids);
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load this list. Reload before retrying.');
        }
        if ($names === []) {
            return $gate->refuse(403, 'Access denied.');
        }
        $form->setData(['selection' => implode(',', array_keys($names))] + ($operation === ReportOperation::Duplicate ? ['name_format' => '<name> (1)'] : []));
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('reporting/action.html.twig', [
            'scope' => $scope, 'operation' => $operation, 'names' => $names, 'form' => $form->createView(), 'return' => $list,
        ]), 200, ReportGate::HEADERS);
    }
}
