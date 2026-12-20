<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class UserAdminController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_admin';
    private const string UNAVAILABLE = 'Unable to load the User. Reload before retrying.';
    private const string NOT_FOUND = 'User not found.';
    private const string STALE = 'The User changed since you opened this page. Reload before retrying.';

    #[Route('/administration/users/new', name: 'user_admin_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/administration/users/{id}/edit', name: 'user_admin_edit', requirements: ['id' => '[1-9][0-9]{0,7}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function edit(
        Request $request,
        ConsoleAccess $console,
        UserAdminGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        int $id = 0,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        if ($id > UserAdminEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }

        $query = $request->query->all();
        if (isset($query['saved']) && !is_string($query['saved'])) {
            return $this->text('Invalid User filter.', 400, $translator);
        }
        $rawTab = $query['tab'] ?? 'general';
        if (!is_string($rawTab) || ($rawTab !== '' && !in_array($rawTab, UserAdminEdit::TABS, true))) {
            return $this->text('Invalid User editor tab.', 400, $translator);
        }
        $tab = $id === 0 ? 'general' : ($rawTab !== '' ? $rawTab : 'general');

        $rawFilter = $query['filter'] ?? '';
        $rawAssociated = $query['associated'] ?? '';
        $rawPage = $query['page'] ?? '1';
        if (!is_string($rawFilter)
            || str_contains($rawFilter, "\0")
            || !mb_check_encoding($rawFilter, 'UTF-8')
            || mb_strlen($rawFilter, 'UTF-8') > 255
            || !is_string($rawAssociated)
            || ($rawAssociated !== '' && !in_array($rawAssociated, ['true', 'false'], true))
            || (!is_string($rawPage) && !is_int($rawPage))
            || preg_match('/\A[1-9][0-9]{0,5}\z/D', (string) $rawPage) !== 1) {
            return $this->text('Invalid User filter.', 400, $translator);
        }
        $filters = [
            'filter' => $rawFilter,
            'associated' => $rawAssociated,
            'page' => (int) $rawPage,
        ];

        try {
            $state = $gateway->find($actor->id, $id, $tab, $filters);
        } catch (UserAdminNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $status = 200;
        $errorMessage = null;
        $invalidField = null;
        $formValues = [
            'username' => is_string($state['username'] ?? null) ? $state['username'] : '',
            'full_name' => is_string($state['full_name'] ?? null) ? $state['full_name'] : '',
            'email_address' => is_string($state['email_address'] ?? null) ? $state['email_address'] : '',
            'realm' => is_int($state['realm'] ?? null) ? $state['realm'] : 0,
            'enabled' => (bool) ($state['enabled'] ?? true),
            'locked' => (bool) ($state['locked'] ?? false),
            'must_change_password' => (bool) ($state['must_change_password'] ?? false),
            'password_change' => (bool) ($state['password_change'] ?? true),
            'graph_settings' => (bool) ($state['graph_settings'] ?? true),
            'show_tree' => (bool) ($state['show_tree'] ?? true),
            'show_list' => (bool) ($state['show_list'] ?? true),
            'show_preview' => (bool) ($state['show_preview'] ?? true),
            'login_opts' => is_int($state['login_opts'] ?? null) ? $state['login_opts'] : 1,
        ];

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $token = $post['_token'] ?? null;
            $tokenId = $id === 0 ? 'user_admin_create' : 'user_admin_edit';

            foreach (['username', 'full_name', 'email_address', 'password', 'password_confirm', 'realm', 'login_opts', 'revision'] as $scalarKey) {
                if (isset($post[$scalarKey]) && !is_scalar($post[$scalarKey])) {
                    return $this->text('Invalid User submission.', 400, $translator);
                }
            }

            $formValues = [
                'username' => trim(self::scalarString($post['username'] ?? null)),
                'full_name' => trim(self::scalarString($post['full_name'] ?? null)),
                'email_address' => trim(self::scalarString($post['email_address'] ?? null)),
                'realm' => is_numeric($post['realm'] ?? null) ? (int) $post['realm'] : 0,
                'enabled' => ($post['enabled'] ?? '') === 'on',
                'locked' => ($post['locked'] ?? '') === 'on',
                'must_change_password' => ($post['must_change_password'] ?? '') === 'on',
                'password_change' => ($post['password_change'] ?? '') === 'on',
                'graph_settings' => ($post['graph_settings'] ?? '') === 'on',
                'show_tree' => ($post['show_tree'] ?? '') === 'on',
                'show_list' => ($post['show_list'] ?? '') === 'on',
                'show_preview' => ($post['show_preview'] ?? '') === 'on',
                'login_opts' => is_numeric($post['login_opts'] ?? null) ? (int) $post['login_opts'] : 1,
            ];

            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken($tokenId, $token))) {
                $errorMessage = $translator->trans('The form token is invalid. Reload the page and try again.', [], self::DOMAIN);
            } else {
                $revision = is_string($post['revision'] ?? null) && $post['revision'] !== '' ? $post['revision'] : null;
                if ($id > 0 && ($revision === null || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1)) {
                    return $this->text('Invalid User revision.', 400, $translator);
                }

                $payload = $formValues + [
                    'password' => self::scalarString($post['password'] ?? null),
                    'password_confirm' => self::scalarString($post['password_confirm'] ?? null),
                ];

                try {
                    $savedId = $gateway->saveGeneral($actor->id, $id, $payload, $id === 0 ? null : $revision);

                    return new RedirectResponse($urls->generate('user_admin_edit', [
                        'id' => $savedId,
                        'tab' => 'general',
                        'saved' => '1',
                    ]), 303, self::HEADERS);
                } catch (UserAdminRejected $error) {
                    $errorMessage = $translator->trans($error->getMessage(), $error->parameters, self::DOMAIN);
                    $invalidField = $error->field;
                } catch (UserAdminConflict) {
                    $status = 409;
                    $errorMessage = $translator->trans(self::STALE, [], self::DOMAIN);
                } catch (UserAdminNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN);
                }
            }
        }

        $saved = $request->isMethod('GET') && ($query['saved'] ?? null) === '1';

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/user_admin_edit.html.twig', [
            'state' => $state,
            'form_values' => $formValues,
            'filters' => $filters,
            'error_message' => $errorMessage,
            'invalid_field' => $invalidField,
            'saved' => $saved,
        ]), $status, self::HEADERS);
    }

    #[Route('/administration/users/{id}/permissions', name: 'user_admin_permissions', requirements: ['id' => '[1-9][0-9]{0,7}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function permissions(
        int $id,
        Request $request,
        ConsoleAccess $console,
        UserAdminGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        if ($id > UserAdminEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }

        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        $section = $post['section'] ?? '';
        $tab = $post['tab'] ?? 'general';

        if (!is_string($section) || !is_string($tab) || !in_array($tab, UserAdminEdit::TABS, true)) {
            return $this->text('Invalid User permission request.', 400, $translator);
        }
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('user_admin_perms', $token))) {
            return $this->text('The form token is invalid. Reload the page and try again.', 403, $translator);
        }
        if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid User revision.', 400, $translator);
        }

        try {
            if ($section === 'realms') {
                $rawRealms = $post['realms'] ?? [];
                if (!is_array($rawRealms)) {
                    return $this->text('Invalid realm selection.', 400, $translator);
                }
                $realmIds = [];
                foreach ($rawRealms as $rv) {
                    if ((!is_string($rv) && !is_int($rv)) || preg_match('/\A[1-9][0-9]{0,6}\z/D', (string) $rv) !== 1) {
                        return $this->text('Invalid realm selection.', 400, $translator);
                    }
                    $realmIds[] = (int) $rv;
                }
                $gateway->saveRealms($actor->id, $id, $realmIds, $revision);
            } elseif ($section === 'settings') {
                $rawSettings = $post['settings'] ?? [];
                if (!is_array($rawSettings)) {
                    return $this->text('Invalid User settings submission.', 400, $translator);
                }
                $parsed = [];
                foreach ($rawSettings as $sk => $sv) {
                    if (!is_string($sk) || !is_scalar($sv) || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $sk) !== 1) {
                        return $this->text('Invalid User settings submission.', 400, $translator);
                    }
                    if ($sk !== 'auth_credential_generation') {
                        $parsed[$sk] = (string) $sv;
                    }
                }
                $gateway->saveSettings($actor->id, $id, $parsed, $revision);
            } elseif ($section === 'policy') {
                $col = $post['policy_column'] ?? '';
                $val = $post['policy_value'] ?? '';
                if (!is_string($col) || (!is_string($val) && !is_int($val)) || preg_match('/\A[12]\z/D', (string) $val) !== 1) {
                    return $this->text('Select a valid default policy.', 400, $translator);
                }
                $gateway->updatePolicy($actor->id, $id, $col, (int) $val, $revision);
            } elseif ($section === 'items') {
                $permKind = $post['perm_kind'] ?? '';
                $op = $post['operation'] ?? '';
                $rawIds = $post['item_ids'] ?? [];
                if (!is_string($permKind) || !is_string($op) || !is_array($rawIds)) {
                    return $this->text('Invalid permission change request.', 400, $translator);
                }
                $itemIds = [];
                foreach ($rawIds as $rawItem) {
                    if ((!is_string($rawItem) && !is_int($rawItem)) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $rawItem) !== 1) {
                        return $this->text('Invalid permission item selection.', 400, $translator);
                    }
                    $itemIds[] = (int) $rawItem;
                }
                $gateway->changePermissions($actor->id, $id, $permKind, $op, array_values(array_unique($itemIds)), $revision);
            } else {
                return $this->text('Unsupported User permission section.', 400, $translator);
            }
        } catch (UserAdminRejected $error) {
            return $this->text($error->getMessage(), 422, $translator, $error->parameters);
        } catch (UserAdminConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (UserAdminNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->text('Save outcome is uncertain. Reload before retrying.', 502, $translator);
        }

        return new RedirectResponse($urls->generate('user_admin_edit', [
            'id' => $id,
            'tab' => $tab,
            'saved' => '1',
        ]), 303, self::HEADERS);
    }

    private static function scalarString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    /** @param array<string, int|string> $params */
    private function text(string $message, int $status, TranslatorInterface $translator, array $params = []): Response
    {
        return new Response($translator->trans($message, $params, self::DOMAIN), $status, self::HEADERS);
    }
}
