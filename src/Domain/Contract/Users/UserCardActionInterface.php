<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract\Users;

use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;

/**
 * A button a module adds to a user's card ({@see \Semitexa\Os\Attribute\AsUsersExtension}).
 * The Users app has already checked that the visitor may see this user; the
 * action decides the rest, in offers() for the button and again in run().
 */
interface UserCardActionInterface
{
    /** Unique among card actions: dotted lowercase words (billing.refund). */
    public function name(): string;

    public function label(): string;

    /** A sentence the visitor confirms before it runs; null runs it at once. */
    public function confirm(): ?string;

    /** Whether the button is on this card for this visitor. */
    public function offers(PlatformUser $user, UserPrincipal $visitor): bool;

    /** Runs it; the result's message is shown under the button, and a redirect is followed. */
    public function run(PlatformUser $user, UserPrincipal $visitor): UiFormSubmitActionResult;
}
