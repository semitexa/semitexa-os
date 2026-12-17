<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Session;

use Semitexa\Core\Session\Attribute\SessionSegment;

/**
 * Who is signed in to the OS console, kept apart from whatever else the host
 * site stores in the session.
 *
 * A public site may well have its own visitor login writing the shared `auth`
 * segment. Reusing it here would mean any signed-in customer satisfies the OS
 * console's gate, so the console keeps its own segment: an admin session is a
 * deliberate, separate act from being a visitor.
 */
/*
 * The plain setters below are not decoration: Session::getPayload() rehydrates
 * a segment through PayloadSerializer::hydrate(), which calls set{Key}() with
 * exactly one argument and skips anything else. A segment whose only mutator is
 * a multi-argument intent method (signIn) writes fine and reads back empty — it
 * looks like a session that silently forgets, and the reason is invisible at
 * every call site.
 */
#[SessionSegment('os_admin')]
final class OsAdminSessionSegment
{
    private ?string $userId = null;
    private ?int $signedInAt = null;
    /** PlatformUser::getCredentialVersion() at sign-in; 0 for a session older than the field. */
    private int $credentialVersion = 0;
    /** Where the visitor was heading before the form interrupted them. */
    private ?string $intendedPath = null;
    /**
     * The handle of this sign-in's row in platform_user_sign_in (SignInRegistry); null for a
     * session signed in before the registry, which OsAdminSession gives one at its next request.
     */
    private ?string $signInHandle = null;

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function getSignedInAt(): ?int
    {
        return $this->signedInAt;
    }

    public function getCredentialVersion(): int
    {
        return $this->credentialVersion;
    }

    public function getSignInHandle(): ?string
    {
        return $this->signInHandle;
    }

    /** @see the class note — required for rehydration, not for callers. */
    public function setSignInHandle(?string $handle): void
    {
        $this->signInHandle = $handle === '' ? null : $handle;
    }

    public function isSignedIn(): bool
    {
        return $this->userId !== null && $this->userId !== '';
    }

    /** @see the class note — required for rehydration, not for callers. */
    public function setUserId(?string $userId): void
    {
        $userId = $userId === null ? null : trim($userId);
        $this->userId = $userId === '' ? null : $userId;
    }

    /** @see the class note — required for rehydration, not for callers. */
    public function setSignedInAt(?int $signedInAt): void
    {
        $this->signedInAt = $signedInAt;
    }

    /** @see the class note — required for rehydration, not for callers. */
    public function setCredentialVersion(?int $credentialVersion): void
    {
        $this->credentialVersion = $credentialVersion ?? 0;
    }

    public function signIn(string $userId, ?int $at = null, int $credentialVersion = 0): void
    {
        $userId = trim($userId);
        if ($userId === '') {
            throw new \InvalidArgumentException('OsAdminSessionSegment userId must be a non-empty string.');
        }

        $this->userId = $userId;
        $this->signedInAt = $at ?? time();
        $this->credentialVersion = $credentialVersion;
        $this->intendedPath = null;
        $this->signInHandle = null;
    }

    public function signOut(): void
    {
        $this->userId = null;
        $this->signedInAt = null;
        $this->credentialVersion = 0;
        $this->intendedPath = null;
        $this->signInHandle = null;
    }

    public function getIntendedPath(): ?string
    {
        return $this->intendedPath;
    }

    public function setIntendedPath(?string $path): void
    {
        $this->intendedPath = $path;
    }
}
