<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Form;

use Kadupul\IdentityAccess\Domain\UserDomainAccessDenied;
use Kadupul\IdentityAccess\Domain\UserDomainConflict;
use Kadupul\IdentityAccess\Domain\UserDomainNotFound;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Refuses unexpected fields, saves a valid User Domain form and draws a refusal on it. */
final readonly class UserDomainSubmission
{
    private const string DOMAIN = 'user_domain';

    public function __construct(private TranslatorInterface $translator) {}

    /** @param FormInterface<*> $form */
    public function refuseExtraFields(FormInterface $form): void
    {
        if (self::hasExtraData($form)) {
            $this->addError($form, 'Unexpected fields were submitted.');
        }
    }

    /**
     * @param FormInterface<*> $form
     * @param array<string, int|string> $parameters
     */
    public function addError(FormInterface $form, string $message, array $parameters = []): void
    {
        $form->addError(new FormError($this->translator->trans($message, $parameters, self::DOMAIN)));
    }

    /**
     * @param FormInterface<*> $form
     * @param \Closure(): Response $save
     * @param string $stale the message for a record changed since the page was opened
     * @param string $uncertain the message for a save that may or may not have happened
     * @return Response|int the answer to the save, or the status to show the form again with
     * @throws UserDomainAccessDenied
     * @throws UserDomainNotFound
     */
    public function save(FormInterface $form, \Closure $save, string $stale, string $uncertain): Response|int
    {
        try {
            return $save();
        } catch (UserDomainRejected $error) {
            $this->addError($error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form, $error->getMessage(), $error->parameters);

            return 422;
        } catch (UserDomainConflict) {
            $this->addError($form, $stale);

            return 409;
        } catch (UserDomainAccessDenied|UserDomainNotFound $error) {
            throw $error;
        } catch (\Throwable) {
            $this->addError($form, $uncertain);

            return 502;
        }
    }

    /** @param FormInterface<*> $form */
    private static function hasExtraData(FormInterface $form): bool
    {
        if ($form->getExtraData() !== []) {
            return true;
        }
        foreach ($form as $child) {
            if (self::hasExtraData($child)) {
                return true;
            }
        }

        return false;
    }
}
