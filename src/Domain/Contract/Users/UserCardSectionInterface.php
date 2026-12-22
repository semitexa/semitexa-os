<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract\Users;

use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** A section a module adds to a user's card ({@see \Semitexa\Os\Attribute\AsUsersExtension}). */
interface UserCardSectionInterface
{
    public function title(): string;

    /**
     * The section's HTML, every value in it escaped by the section; null when
     * it has nothing for this user or this visitor. A section that throws is
     * shown as unavailable and the rest of the card still renders.
     */
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string;
}
