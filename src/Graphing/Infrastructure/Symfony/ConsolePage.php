<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Graphing\Application\Query\AccessRefusal;
use Kadupul\Graphing\Domain\EditConflicted;
use Kadupul\Graphing\Domain\EditRefusal;
use Kadupul\Graphing\Domain\EditTargetMissing;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\TemplateEditorForm;
use Kadupul\IdentityAccess\Contract\Actor;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The answers one console page gives in its own translation domain: its plain private
 * responses, and how the refusals of a read or a change become them or errors on its form.
 *
 * Messages reach the translator as variables here, so translation:extract does not see
 * them; tests/Symfony/ConsolePageMessagesTest.php holds the catalogs to them.
 */
final readonly class ConsolePage
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    public const string SAVE_UNCERTAIN = 'Save outcome is uncertain. Reload before retrying.';
    public const string ACTION_UNCERTAIN = 'Action outcome is uncertain. Reload before retrying.';
    private const string DENIED = 'Access denied.';
    private const string EXTRA_FIELDS = 'Unexpected fields were submitted.';
    private const string TOO_MANY = 'Select up to %count% rows at a time.';

    public function __construct(private TranslatorInterface $translator, private string $domain, private string $unavailable) {}

    /** @param array<string, string|int> $parameters */
    public function trans(string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, $this->domain);
    }

    /** @param array<string, string|int> $parameters */
    public function error(string $message, array $parameters = []): FormError
    {
        return new FormError($this->trans($message, $parameters));
    }

    /**
     * @param array<string, string|int> $parameters
     * @param array<string, string> $headers
     */
    public function text(string $message, int $status, array $parameters = [], array $headers = []): Response
    {
        return new Response($this->trans($message, $parameters), $status, self::HEADERS + $headers);
    }

    public function unavailable(): Response
    {
        return $this->text($this->unavailable, 503, headers: ['Retry-After' => '30']);
    }

    public function denied(AccessRefusal $error): Response
    {
        return $this->text(self::DENIED, $error->unauthenticated ? 401 : 403);
    }

    /** 303 after a change; 302 for an old link. */
    public function redirect(string $url, int $status = 303): RedirectResponse
    {
        return new RedirectResponse($url, $status, self::HEADERS);
    }

    /**
     * The page itself; a HEAD request renders nothing.
     *
     * @param \Closure(): string $body
     */
    public function html(Request $request, \Closure $body, int $status = 200): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $body(), $status, self::HEADERS);
    }

    /**
     * Refuses a request with no console session, then applies the page's permission check.
     *
     * @template T
     * @param \Closure(): T $authorize
     * @return T|Response
     */
    public function admit(?Actor $session, \Closure $authorize): mixed
    {
        if ($session === null) {
            return $this->text(self::DENIED, 401);
        }
        try {
            return $authorize();
        } catch (AccessRefusal $error) {
            return $this->denied($error);
        } catch (\Throwable) {
            return $this->unavailable();
        }
    }

    /**
     * What a read returned, or the response that refuses it. A failure the page does not
     * name here is a failed read.
     *
     * @template T
     * @param \Closure(): T $read
     * @param ?string $missing shown with 404 for a record that does not exist
     * @param ?string $also a second missing message, shown when the failure carries it
     * @param ?int $rejected the status for a refused request
     * @return T|Response
     */
    public function read(\Closure $read, ?string $missing = null, ?string $also = null, ?int $rejected = null): mixed
    {
        try {
            return $read();
        } catch (AccessRefusal $error) {
            return $this->denied($error);
        } catch (\Throwable $error) {
            return match (true) {
                $missing !== null && $error instanceof EditTargetMissing => $this->missing($error, $missing, $also),
                $rejected !== null && $error instanceof EditRefusal => $this->text($error->getMessage(), $rejected, $error->parameters),
                default => $this->unavailable(),
            };
        }
    }

    /** The posted revision when the request carries the token of this change and a revision, else null. */
    public function postedRevision(Request $request, CsrfTokenManagerInterface $csrf, string $tokenId): ?string
    {
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;

        return is_string($token) && $csrf->isTokenValid(new CsrfToken($tokenId, $token)) && self::isRevision($revision) ? $revision : null;
    }

    /** @phpstan-assert-if-true non-empty-string $revision */
    public static function isRevision(mixed $revision): bool
    {
        return is_string($revision) && preg_match('/\A[a-f0-9]{64}\z/D', $revision) === 1;
    }

    /**
     * A change posted without a form: what it returned, or the plain refusal.
     *
     * @param \Closure(): Response $change
     * @param ?int $rejected the status for a refused change; without it a refusal is an uncertain outcome
     */
    public function act(\Closure $change, string $missing, string $stale, ?int $rejected = null, string $uncertain = self::ACTION_UNCERTAIN): Response
    {
        try {
            return $change();
        } catch (AccessRefusal $error) {
            return $this->denied($error);
        } catch (EditTargetMissing) {
            return $this->text($missing, 404);
        } catch (EditConflicted) {
            return $this->text($stale, 409);
        } catch (\Throwable $error) {
            return $rejected !== null && $error instanceof EditRefusal
                ? $this->text($error->getMessage(), $rejected, $error->parameters)
                : $this->text($uncertain, 502);
        }
    }

    /** @param FormInterface<*> $form */
    public function refuseExtraFields(FormInterface $form): void
    {
        if (TemplateEditorForm::hasExtraData($form)) {
            $form->addError($this->error(self::EXTRA_FIELDS));
        }
    }

    /**
     * Handles an editor form: the response that ends the request, or the status to draw the form with.
     *
     * @param FormInterface<*> $form
     * @param \Closure(): (Response|int) $change as for submit()
     * @param ?\Closure(FormInterface<*>, ?string): FormInterface<*> $target as for submit()
     */
    public function edit(Request $request, FormInterface $form, \Closure $change, string $missing, string $stale, ?string $also = null, ?\Closure $target = null): Response|int
    {
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $this->refuseExtraFields($form);
            if ($form->isValid()) {
                return $this->submit($form, $change, $missing, $stale, also: $also, target: $target);
            }
        }

        return $request->isMethod('POST') ? 422 : 200;
    }

    /**
     * Handles a bulk action confirmation, which posts one revision for every selected row.
     *
     * @param FormInterface<*> $form
     * @param list<int> $ids
     * @param \Closure(array<int, string>): Response $apply
     */
    public function bulk(Request $request, FormInterface $form, array $ids, string $invalid, \Closure $apply, string $missing, string $stale): Response|int
    {
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $this->refuseExtraFields($form);
            $revisions = BulkSelection::revisions($form->get('revisions')->getData(), $ids);
            if ($revisions === null) {
                $form->addError($this->error($invalid));
            }
            if ($form->isValid() && $revisions !== null) {
                return $this->submit($form, static fn(): Response => $apply($revisions), $missing, $stale, self::ACTION_UNCERTAIN);
            }
        }

        return $request->isMethod('POST') ? 422 : 200;
    }

    /**
     * Runs a submitted change. A refusal the user can act on is drawn on the form and
     * answered with the status to redraw it with; the others end the request.
     *
     * @param FormInterface<*> $form
     * @param \Closure(): (Response|int) $change the response that ends a success, or the status to redraw with after adding its own error
     * @param ?string $missing shown with 404 for a record that does not exist; null shows the failure's own message
     * @param ?string $also a second missing message, shown when the failure carries it
     * @param ?\Closure(FormInterface<*>, ?string): FormInterface<*> $target where a refusal about a field is drawn
     */
    public function submit(FormInterface $form, \Closure $change, ?string $missing, string $stale, string $uncertain = self::SAVE_UNCERTAIN, ?string $also = null, ?\Closure $target = null): Response|int
    {
        try {
            return $change();
        } catch (AccessRefusal $error) {
            return $this->denied($error);
        } catch (EditRefusal $error) {
            $control = $target === null ? TemplateEditorForm::target($form, $error->field) : $target($form, $error->field);
            $control->addError($this->error($error->getMessage(), $error->parameters));

            return 422;
        } catch (EditConflicted) {
            $form->addError($this->error($stale));

            return 409;
        } catch (EditTargetMissing $error) {
            return $this->missing($error, $missing, $also);
        } catch (\Throwable) {
            $form->addError($this->error($uncertain));

            return 502;
        }
    }

    /**
     * The selected ids of a bulk action, or the response that refuses them: a malformed or
     * oversized selection is refused, and an empty link returns to the list.
     *
     * @param ?list<int> $ids
     * @return list<int>|Response
     */
    public function selection(Request $request, ?array $ids, int $maximum, string $invalid, string $listUrl): array|Response
    {
        $posted = $request->isMethod('POST');
        if ($ids === null) {
            return $this->text($invalid, $posted ? 422 : 400);
        }
        if (count($ids) > $maximum) {
            return $this->text(self::TOO_MANY, $posted ? 422 : 400, ['%count%' => $maximum]);
        }
        if ($ids === []) {
            return $posted ? $this->text($invalid, 422) : $this->redirect($listUrl);
        }

        return $ids;
    }

    /**
     * The answer for an old script URL: a posted old form is refused, a link the page knows
     * is followed and any other action is refused.
     *
     * @param \Closure(string, array<mixed>): ?Response $follow null for an action the page no longer takes;
     *     \InvalidArgumentException for a malformed link
     */
    public function legacy(Request $request, \Closure $follow, string $expired, string $invalid, string $unsupported, string $default = ''): Response
    {
        if ($request->isMethod('POST')) {
            return $this->text($expired, 409);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? $default;
        if (!is_string($action)) {
            return $this->text($invalid, 400);
        }
        try {
            return $follow($action, $query) ?? $this->text($unsupported, 405, headers: ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text($invalid, 400);
        }
    }

    private function missing(EditTargetMissing $error, ?string $missing, ?string $also): Response
    {
        return $this->text($also !== null && $error->getMessage() === $also ? $also : $missing ?? $error->getMessage(), 404);
    }
}
