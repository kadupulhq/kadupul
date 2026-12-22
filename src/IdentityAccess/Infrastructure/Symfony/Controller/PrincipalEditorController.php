<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\PrincipalEditorGateway;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\EditConflict;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Domain\EditTargetNotFound;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalResponses;
use Kadupul\IdentityAccess\Infrastructure\Symfony\SubmittedValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The editor of a user or a user group: the General form and the permission,
 * realm and settings tabs. The routes and their realm stay on each concrete
 * action, where the entry-point classifier reads them.
 */
abstract readonly class PrincipalEditorController
{
    public function __construct(private ConsoleAccess $console, private PrincipalResponses $responses) {}

    abstract protected function kind(): PrincipalKind;

    /** @return list<string> the fields of the General form that must be single values */
    abstract protected function scalarFields(): array;

    /**
     * @param array<string, mixed> $state
     * @return array<string, bool|int|string> the General form as stored
     */
    abstract protected function storedValues(array $state): array;

    /**
     * @param array<mixed> $post
     * @param array<string, bool|int|string> $stored the General form as stored, for a field that the browser does not submit
     * @return array<string, bool|int|string> the General form as submitted, which a refused save shows again
     */
    abstract protected function submittedValues(array $post, array $stored): array;

    /**
     * Submitted values that are saved but never sent back to the browser.
     *
     * @param array<mixed> $post
     * @return array<string, string>
     */
    protected function secretValues(array $post): array
    {
        return [];
    }

    protected function editPage(Request $request, PrincipalEditorGateway $gateway, int $id): Response
    {
        $kind = $this->kind();
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->responses->text($kind, 'Access denied.', 401);
        }
        if ($id > $kind->maxId()) {
            return $this->responses->text($kind, $kind->message('not_found'), 404);
        }

        $query = $request->query->all();
        if (isset($query['saved']) && !is_string($query['saved'])) {
            return $this->responses->text($kind, $kind->message('invalid_filter'), 400);
        }
        $rawTab = $query['tab'] ?? 'general';
        if (!is_string($rawTab) || ($rawTab !== '' && !$kind->hasTab($rawTab))) {
            return $this->responses->text($kind, $kind->message('invalid_tab'), 400);
        }
        $filters = self::filters($query);
        if ($filters === null) {
            return $this->responses->text($kind, $kind->message('invalid_filter'), 400);
        }

        try {
            $state = $gateway->find($actor->id, $id, $id === 0 || $rawTab === '' ? 'general' : $rawTab, $filters);
        } catch (EditTargetNotFound) {
            return $this->responses->text($kind, $kind->message('not_found'), 404);
        } catch (\Throwable) {
            return $this->responses->unavailable($kind, $kind->message('unavailable'));
        }

        $status = 200;
        $errorMessage = null;
        $invalidField = null;
        $formValues = $this->storedValues($state);

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            if (!SubmittedValue::areScalar($post, $this->scalarFields())) {
                return $this->responses->text($kind, $kind->message('invalid_submission'), 400);
            }
            $formValues = $this->submittedValues($post, $formValues);

            if (!$this->responses->hasValidToken($kind->id($id === 0 ? 'create' : 'edit'), $post['_token'] ?? null)) {
                $errorMessage = $this->responses->translate($kind, 'The form token is invalid. Reload the page and try again.');
            } else {
                $revision = is_string($post['revision'] ?? null) ? $post['revision'] : '';
                if ($id > 0 && !self::isRevision($revision)) {
                    return $this->responses->text($kind, $kind->message('invalid_revision'), 400);
                }

                try {
                    $savedId = $gateway->saveGeneral($actor->id, $id, $formValues + $this->secretValues($post), $id === 0 ? null : $revision);

                    return $this->saved($kind, $savedId, 'general');
                } catch (EditRejected $error) {
                    $errorMessage = $this->responses->translate($kind, $error->getMessage(), $error->parameters);
                    $invalidField = $error->field;
                } catch (EditConflict) {
                    $status = 409;
                    $errorMessage = $this->responses->translate($kind, $kind->message('stale'));
                } catch (EditTargetNotFound) {
                    return $this->responses->text($kind, $kind->message('not_found'), 404);
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $this->responses->translate($kind, 'Save outcome is uncertain. Reload before retrying.');
                }
            }
        }

        return $this->responses->page($request, 'identity_access/' . $kind->id('edit') . '.html.twig', [
            'state' => $state,
            'form_values' => $formValues,
            'filters' => $filters,
            'error_message' => $errorMessage,
            'invalid_field' => $invalidField,
            'saved' => $request->isMethod('GET') && ($query['saved'] ?? null) === '1',
        ], $status);
    }

    protected function changePermissions(Request $request, PrincipalEditorGateway $gateway, int $id): Response
    {
        $kind = $this->kind();
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return $this->responses->text($kind, 'Access denied.', 401);
        }
        if ($id > $kind->maxId()) {
            return $this->responses->text($kind, $kind->message('not_found'), 404);
        }

        $post = $request->request->all();
        $revision = $post['revision'] ?? null;
        $section = $post['section'] ?? '';
        $tab = $post['tab'] ?? 'general';

        if (!is_string($section) || !is_string($tab) || !$kind->hasTab($tab)) {
            return $this->responses->text($kind, $kind->message('invalid_permission_request'), 400);
        }
        if (!$this->responses->hasValidToken($kind->id('perms'), $post['_token'] ?? null)) {
            return $this->responses->text($kind, 'The form token is invalid. Reload the page and try again.', 403);
        }
        if (!is_string($revision) || !self::isRevision($revision)) {
            return $this->responses->text($kind, $kind->message('invalid_revision'), 400);
        }

        try {
            $invalid = match ($section) {
                'realms' => self::saveRealms($gateway, $actor->id, $id, $post, $revision),
                'settings' => self::saveSettings($gateway, $actor->id, $id, $post, $revision) ? null : $kind->message('invalid_settings'),
                'policy' => self::savePolicy($gateway, $actor->id, $id, $post, $revision),
                'items' => self::saveItems($gateway, $actor->id, $id, $post, $revision),
                default => $kind->message('unsupported_section'),
            };
        } catch (EditRejected $error) {
            return $this->responses->text($kind, $error->getMessage(), 422, $error->parameters);
        } catch (EditConflict) {
            return $this->responses->text($kind, $kind->message('stale'), 409);
        } catch (EditTargetNotFound) {
            return $this->responses->text($kind, $kind->message('not_found'), 404);
        } catch (\Throwable) {
            return $this->responses->text($kind, 'Save outcome is uncertain. Reload before retrying.', 502);
        }

        return $invalid === null ? $this->saved($kind, $id, $tab) : $this->responses->text($kind, $invalid, 400);
    }

    private function saved(PrincipalKind $kind, int $id, string $tab): Response
    {
        return $this->responses->redirect($kind->id('edit'), ['id' => $id, 'tab' => $tab, 'saved' => '1'], 303);
    }

    /**
     * @param array<mixed> $query
     * @return array{filter: string, associated: string, page: int}|null null when a filter is malformed
     */
    private static function filters(array $query): ?array
    {
        $filter = $query['filter'] ?? '';
        $associated = $query['associated'] ?? '';
        $page = $query['page'] ?? '1';
        if (!is_string($filter)
            || str_contains($filter, "\0")
            || !mb_check_encoding($filter, 'UTF-8')
            || mb_strlen($filter, 'UTF-8') > 255
            || !in_array($associated, ['', 'true', 'false'], true)
            || (!is_string($page) && !is_int($page))
            || preg_match('/\A[1-9][0-9]{0,5}\z/D', (string) $page) !== 1) {
            return null;
        }

        return ['filter' => $filter, 'associated' => $associated, 'page' => (int) $page];
    }

    private static function isRevision(string $revision): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $revision) === 1;
    }

    /**
     * @param array<mixed> $post
     * @return string|null what is wrong with the request, or null once saved
     */
    private static function saveRealms(PrincipalEditorGateway $gateway, int $actorId, int $id, array $post, string $revision): ?string
    {
        $realmIds = self::decimalIds($post['realms'] ?? [], 7);
        if ($realmIds === null) {
            return 'Invalid realm selection.';
        }
        $gateway->saveRealms($actorId, $id, $realmIds, $revision);

        return null;
    }

    /**
     * @param array<mixed> $post
     * @return bool false when the settings are malformed, which each kind words its own way
     */
    private static function saveSettings(PrincipalEditorGateway $gateway, int $actorId, int $id, array $post, string $revision): bool
    {
        $rawSettings = $post['settings'] ?? [];
        if (!is_array($rawSettings)) {
            return false;
        }
        $settings = [];
        foreach ($rawSettings as $name => $value) {
            if (!is_string($name) || !is_scalar($value) || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $name) !== 1) {
                return false;
            }
            if ($name !== 'auth_credential_generation') {
                $settings[$name] = (string) $value;
            }
        }
        $gateway->saveSettings($actorId, $id, $settings, $revision);

        return true;
    }

    /**
     * @param array<mixed> $post
     * @return string|null what is wrong with the request, or null once saved
     */
    private static function savePolicy(PrincipalEditorGateway $gateway, int $actorId, int $id, array $post, string $revision): ?string
    {
        $column = $post['policy_column'] ?? '';
        $value = $post['policy_value'] ?? '';
        if (!is_string($column) || (!is_string($value) && !is_int($value)) || preg_match('/\A[12]\z/D', (string) $value) !== 1) {
            return 'Select a valid default policy.';
        }
        $gateway->updatePolicy($actorId, $id, $column, (int) $value, $revision);

        return null;
    }

    /**
     * @param array<mixed> $post
     * @return string|null what is wrong with the request, or null once saved
     */
    private static function saveItems(PrincipalEditorGateway $gateway, int $actorId, int $id, array $post, string $revision): ?string
    {
        $permissionKind = $post['perm_kind'] ?? '';
        $operation = $post['operation'] ?? '';
        $rawIds = $post['item_ids'] ?? [];
        if (!is_string($permissionKind) || !is_string($operation) || !is_array($rawIds)) {
            return 'Invalid permission change request.';
        }
        $itemIds = self::decimalIds($rawIds, 10);
        if ($itemIds === null) {
            return 'Invalid permission item selection.';
        }
        $gateway->changePermissions($actorId, $id, $permissionKind, $operation, array_values(array_unique($itemIds)), $revision);

        return null;
    }

    /** @return list<int>|null null when $raw is not a list of decimal ids of at most $digits digits */
    private static function decimalIds(mixed $raw, int $digits): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $id) {
            if ((!is_string($id) && !is_int($id)) || preg_match('/\A[1-9][0-9]*\z/D', (string) $id) !== 1 || strlen((string) $id) > $digits) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }
}
