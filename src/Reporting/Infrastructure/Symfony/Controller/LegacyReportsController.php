<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Controller;

use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Symfony\ReportGate;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * reports_admin.php and reports_user.php: a GET is redirected to the matching
 * page after the page realm is checked, and a legacy POST answers 409, because
 * its form, CSRF token and ids belong to the retired page. Each destination
 * checks the report itself.
 */
final readonly class LegacyReportsController
{
    private const array TABS = ['details', 'items', 'preview', 'events'];

    #[Route('/reports/{scope}/legacy', name: 'reporting_reports_legacy', requirements: ['scope' => 'admin|user'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(ReportScope $scope, Request $request, ReportGate $gate, UrlGeneratorInterface $urls): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($request->isMethod('POST')) {
            return $gate->refuse(409, 'This legacy form has expired. Open Reports and submit a new form.');
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        $id = self::id($query['id'] ?? '0');
        if (!is_string($action) || $id === null) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        $scopeValue = $scope->value;
        $to = match ($action) {
            '' => $urls->generate($scope->listRoute()),
            'edit' => $id === 0 ? $urls->generate('reporting_report_create', ['scope' => $scopeValue])
                : $urls->generate('reporting_report_edit', ['scope' => $scopeValue, 'id' => $id] + (in_array($query['tab'] ?? null, self::TABS, true) ? ['tab' => $query['tab']] : [])),
            'item_edit' => $this->item($scopeValue, $id, $query['item_id'] ?? '0', $urls),
            default => null,
        };
        if ($to === null) {
            return $gate->refuse(400, 'Open Reports and use its current forms.');
        }
        return new RedirectResponse($to, 302, ReportGate::HEADERS);
    }

    private function item(string $scope, int $id, mixed $item, UrlGeneratorInterface $urls): ?string
    {
        $item = self::id($item);
        if ($id === 0 || $item === null) {
            return null;
        }
        return $item === 0 ? $urls->generate('reporting_report_item_create', ['scope' => $scope, 'id' => $id])
            : $urls->generate('reporting_report_item_edit', ['scope' => $scope, 'id' => $id, 'item' => $item]);
    }

    /** A legacy id: empty or digits within the column range; anything else is refused, never cast. */
    private static function id(mixed $value): ?int
    {
        if ($value === '') {
            return 0;
        }
        return is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1 && (int) $value <= 4294967295 ? (int) $value : null;
    }
}
