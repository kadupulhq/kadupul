<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Port\DataQueryTemplateStore;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataQueryActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Confirms, then applies, deleting or duplicating the Data Queries selected on the list (data_queries.php "actions"). */
final readonly class DataQueryActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_query';
    private const string INVALID = 'Invalid Data Query selection.';

    #[Route('/data-collection/queries/actions/{operation}', name: 'data_query_action', requirements: ['operation' => 'delete|duplicate'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, DataQueryTemplateAccess $access, DataQueryTemplateStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (DataQueryTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->message('Unable to load the data query. Reload before retrying.', 502, $translator);
        }
        try {
            $ids = self::ids($request->query->all()['ids'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return $this->message($error->getMessage(), 400, $translator);
        }
        try {
            $selected = $store->findQueries($ids);
        } catch (\Throwable) {
            return $this->message('Unable to load the data query. Reload before retrying.', 502, $translator);
        }
        if (count($selected) !== count($ids)) {
            return $this->message(DataQueryTemplateStore::MISSING, 404, $translator);
        }
        $duplicate = $operation === 'duplicate';
        // data_queries.php disabled the checkbox of a data query a graph uses; the confirmation says why it cannot continue.
        $used = !$duplicate && array_any($selected, static fn(DataQueryRecord $query): bool => $query->graphs > 0);
        $form = $forms->create(DataQueryActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(DataQueryRecord $query): string => $query->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + ($duplicate ? ['name_format' => DataQueryRecord::NAME_FORMAT] : []), [
            'duplicate' => $duplicate,
            'action' => $urls->generate('data_query_action', ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $revisions = self::revisions($ids, self::field($data, 'selection'), self::field($data, 'revisions'));
                    if ($duplicate) {
                        $store->duplicateQueries($actor->id, $ids, $revisions, self::field($data, 'name_format'));
                    } else {
                        $store->deleteQueries($actor->id, $ids, $revisions);
                    }
                    return new RedirectResponse($urls->generate('admin_data_queries'), 303, self::HEADERS);
                } catch (DataQueryTemplateAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (\InvalidArgumentException $error) {
                    $status = match ($error->getMessage()) {
                        DataQueryTemplateStore::STALE, DataQueryTemplateStore::IN_USE => 409,
                        DataQueryTemplateStore::MISSING => 404,
                        default => 422,
                    };
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($duplicate
                        ? $translator->trans('Duplicate outcome is uncertain. Check the Data Query list before retrying.', [], self::DOMAIN)
                        : $translator->trans('Delete outcome is uncertain. Check the Data Query list before retrying.', [], self::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_query_action.html.twig', [
            'operation' => $operation,
            'queries' => array_values($selected),
            'used' => $used,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /** @param array<mixed> $data */
    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused before any read.
     *
     * @return list<int> ascending and distinct
     */
    private static function ids(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            throw new \InvalidArgumentException('Select at least one Data Query.');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if (count($raw) > DataQueryTemplateStore::MAX_SELECTION) {
            throw new \InvalidArgumentException('Select at most 100 Data Queries at a time.');
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,7}\z/D', $id) !== 1 || (int) $id > DataQueryRecord::MAX_ID) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * The posted selection must be the one in the URL, with one revision per selected data query.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function revisions(array $ids, string $selection, string $revisions): array
    {
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids || array_any($decoded, static fn(mixed $revision): bool => !is_string($revision))) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        /** @var array<int, string> $decoded */
        return $decoded;
    }
}
