<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Platform\User\Application\Service\PasswordHasher;

/** Why a new password was not taken, in the console's language. */
final class OsPasswordRefusal
{
    /**
     * The hasher owns the policy, and only it refuses. What it refuses today is said in the console's
     * words; a rule it gets later is told in its own ($told) until it has some here.
     */
    public static function said(#[\SensitiveParameter] string $password, ?string $told, OsWords $words): string
    {
        return match (true) {
            trim($password) === '' => $words->say('os.refused.enter-new-password'),
            $told === null || mb_strlen($password) < PasswordHasher::MIN_LENGTH => $words->say('os.refused.short-password', ['min' => PasswordHasher::MIN_LENGTH]),
            default => $told,
        };
    }
}
