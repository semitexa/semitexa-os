<?php

declare(strict_types=1);

namespace Semitexa\Os\Auth;

use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppAccessSubjectSourceInterface;

/**
 * The person at a machine whose console asks for no sign-in (an `os` install,
 * the default there): presented to its protected routes.
 *
 * Those routes are `#[AsProtectedPayload]`, and with nobody signed in every
 * one of them answered 401 — the shell opened and nothing behind it did. The
 * console's own gate already let this person through; the authorization
 * layer before it had nobody to let through.
 *
 * To the app access rule they are the install's owner: read as a guest, they
 * lost the Terminal, Queues and Updates of their own machine.
 */
final readonly class OsDesktopPrincipal implements AuthenticatableInterface, AppAccessSubjectSourceInterface
{
    public function getId(): string
    {
        return 'os-desktop';
    }

    public function getAuthIdentifierName(): string
    {
        return 'os_desktop';
    }

    public function getAuthIdentifier(): string
    {
        return 'os-desktop';
    }

    public function appAccessSubject(?string $tenantId): AppAccessSubject
    {
        return AppAccessSubject::owner($this->getId());
    }
}
