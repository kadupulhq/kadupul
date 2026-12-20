<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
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

final readonly class UserGroupAdminActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_group';
    private const string UNAVAILABLE = 'Unable to load User Groups. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected User Groups no longer exist.';
    private const string STALE = 'One or more selected User Groups changed since you opened this page. Reload before retrying.';

    #[Route(
        '/administration/user-groups/actions/{operation}',
        name: 'user_group_action',
        requirements: ['operation' => 'delete|copy|enable|disable'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        UserGroupGateway $gateway,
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

        $ids = self::parseIds($rawIds, UserGroupEdit::ID_MAX);
        if ($ids === null || $ids === []) {
            return $this->text('Select at least one User Group.', 400, $translator);
        }
        if (count($ids) > UserGroupEdit::MAX_SELECTION) {
            return $this->text('Select up to %count% rows at a time.', 400, $translator, ['%count%' => UserGroupEdit::MAX_SELECTION]);
        }

        try {
            $items = $gateway->select($actor->id, $operation, $ids);
        } catch (UserGroupNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (UserGroupRejected $error) {
            return $this->text($error->getMessage(), 400, $translator, $error->parameters);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $status = 200;
        $errorMessage = null;
        $groupPrefix = 'New Group';

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $token = $post['_token'] ?? null;
            $rawRevisions = $post['revisions'] ?? null;
            $rawPrefix = $post['group_prefix'] ?? 'New Group';

            if (!is_string($rawPrefix)) {
                return $this->text('Invalid User Group action request.', 400, $translator);
            }
            $groupPrefix = trim($rawPrefix);

            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('user_group_action', $token))) {
                $errorMessage = $translator->trans('The form token is invalid. Reload the page and try again.', [], self::DOMAIN);
            } else {
                $revisions = self::parseRevisions($rawRevisions, $ids);
                if ($revisions === null) {
                    return $this->text('Invalid User Group revision map.', 400, $translator);
                }
                try {
                    $gateway->apply($actor->id, $operation, $revisions, $groupPrefix);

                    return new RedirectResponse($urls->generate('admin_user_groups'), 303, self::HEADERS);
                } catch (UserGroupRejected $error) {
                    $errorMessage = $translator->trans($error->getMessage(), $error->parameters, self::DOMAIN);
                } catch (UserGroupConflict) {
                    $status = 409;
                    $errorMessage = $translator->trans(self::STALE, [], self::DOMAIN);
                } catch (UserGroupNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $translator->trans('Action outcome is uncertain. Reload before retrying.', [], self::DOMAIN);
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/user_group_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'group_prefix' => $groupPrefix,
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
            if ((!is_int($item) && !is_string($item)) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $item) !== 1) {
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

    /** @param array<string, int|string> $params */
    private function text(string $message, int $status, TranslatorInterface $translator, array $params = []): Response
    {
        return new Response($translator->trans($message, $params, self::DOMAIN), $status, self::HEADERS);
    }
}
