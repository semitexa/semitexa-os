<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Session;

use Semitexa\Core\Session\Attribute\SessionSegment;

/**
 * The act under way in this session: an owner acting as a user (platform-user's ActingAsUser).
 * Beside the console's own segment, never in it: the owner's sign-in stays what it was, and
 * dropping this is all it takes to be back in it.
 */
#[SessionSegment('os_acting')]
final class OsActingSegment
{
    private ?string $handle = null;

    private string $from = '';

    public function getHandle(): ?string
    {
        return $this->handle;
    }

    public function setHandle(#[\SensitiveParameter] ?string $handle): void
    {
        $this->handle = $handle === '' ? null : $handle;
    }

    /** The site whose console the owner came from; '' is the install's own. */
    public function getFrom(): string
    {
        return $this->from;
    }

    public function setFrom(string $from): void
    {
        $this->from = $from;
    }
}
