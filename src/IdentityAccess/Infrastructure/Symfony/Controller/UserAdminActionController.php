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

final readonly class UserAdminActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_admin';
    private const string UNAVAILABLE = 'Unable to load Users. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Users no longer exist.';
    private const string STALE = 'One or more selected Users changed since you opened this page. Reload before retrying.';

    #[Route(
        '/administration/users/actions/{operation}',
        name: 'user_admin_action',
        requirements: ['operation' => 'delete|copy|enable|disable|batch-copy'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        UserAdminGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }

        $rawIds = $request->isMethod('POST')
            ? ($request->request->all()['ids'] ?? null)
            : ($request->query->all()['ids'] ?? ($request->query->all()['id'] ?? null));

        $ids = self::parseIds($rawIds, UserAdminEdit::ID_MAX);
        if ($ids === null || $ids === []) {
            return $this->text('Select at least one User.', 400, $translator);
        }
        if (count($ids) > UserAdminEdit::MAX_SELECTION) {
            return $this->text('Select up to %count% rows at a time.', 400, $translator, ['%count%' => UserAdminEdit::MAX_SELECTION]);
        }
        if ($operation === 'copy' && count($ids) > 1) {
            return $this->text('Select a single User to copy.', 400, $translator);
        }

        try {
            $selection = $gateway->select($actor->id, $operation, $ids);
        } catch (UserAdminNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (UserAdminRejected $error) {
            return $this->text($error->getMessage(), 400, $translator, $error->parameters);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $status = 200;
        $errorMessage = null;
        $options = [
            'new_username' => '',
            'new_fullname' => '',
            'new_realm' => 0,
            'template_user' => array_key_first($selection['template_users']) ?? 0,
        ];

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $token = $post['_token'] ?? null;
            $rawRevisions = $post['revisions'] ?? null;

            foreach (['new_username', 'new_fullname', 'new_realm', 'template_user'] as $optKey) {
                if (isset($post[$optKey]) && !is_scalar($post[$optKey])) {
                    return $this->text('Invalid User action request.', 400, $translator);
                }
            }

            $options = [
                'new_username' => trim(self::scalarString($post['new_username'] ?? null)),
                'new_fullname' => trim(self::scalarString($post['new_fullname'] ?? null)),
                'new_realm' => is_numeric($post['new_realm'] ?? null) ? (int) $post['new_realm'] : 0,
                'template_user' => is_numeric($post['template_user'] ?? null) ? (int) $post['template_user'] : 0,
            ];

            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('user_admin_action', $token))) {
                $errorMessage = $translator->trans('The form token is invalid. Reload the page and try again.', [], self::DOMAIN);
            } else {
                $revisions = self::parseRevisions($rawRevisions, $ids);
                if ($revisions === null) {
                    return $this->text('Invalid User revision map.', 400, $translator);
                }
                try {
                    $gateway->apply($actor->id, $operation, $revisions, $options);

                    return new RedirectResponse($urls->generate('admin_users'), 303, self::HEADERS);
                } catch (UserAdminRejected $error) {
                    $errorMessage = $translator->trans($error->getMessage(), $error->parameters, self::DOMAIN);
                } catch (UserAdminConflict) {
                    $status = 409;
                    $errorMessage = $translator->trans(self::STALE, [], self::DOMAIN);
                } catch (UserAdminNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $translator->trans('Action outcome is uncertain. Reload before retrying.', [], self::DOMAIN);
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/user_admin_action.html.twig', [
            'operation' => $operation,
            'items' => $selection['items'],
            'realms' => $selection['realms'],
            'template_users' => $selection['template_users'],
            'options' => $options,
            'error_message' => $errorMessage,
        ]), $status, self::HEADERS);
    }

    /** @return list<int>|null */
    private static function parseIds(mixed $raw, int $max): ?array
    {
        if ($raw === null) {
            return [];
        }
        $list = is_array($raw) ? $raw : [$raw];
        $ids = [];
        foreach ($list as $item) {
            if ((!is_int($item) && !is_string($item)) || preg_match('/\A[1-9][0-9]{0,7}\z/D', (string) $item) !== 1) {
                return null;
            }
            $val = (int) $item;
            if ($val < 1 || $val > $max) {
                return null;
            }
            $ids[$val] = $val;
        }

        return array_values($ids);
    }

    /**
     * @param list<int> $expectedIds
     * @return array<int, string>|null
     */
    private static function parseRevisions(mixed $raw, array $expectedIds): ?array
    {
        if (!is_array($raw) || count($raw) !== count($expectedIds)) {
            return null;
        }
        $revisions = [];
        foreach ($expectedIds as $id) {
            $rev = $raw[$id] ?? ($raw[(string) $id] ?? null);
            if (!is_string($rev) || preg_match('/\A[a-f0-9]{64}\z/D', $rev) !== 1) {
                return null;
            }
            $revisions[$id] = $rev;
        }

        return $revisions;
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
