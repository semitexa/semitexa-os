<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

use Semitexa\Os\Application\Service\OsWords;

/** The choices the Users grid and the user card show, in one place, in the language of the console. */
final class UsersFields
{
    private const array ROLES = ['owner' => 'danger', 'admin' => 'warning', 'editor' => 'neutral', 'member' => 'neutral'];

    private const array STATUSES = ['active' => 'success', 'disabled' => 'neutral'];

    /** @return array<string, array{label: string, tone: string}> */
    public static function roles(OsWords $words): array
    {
        return self::choices($words, 'roles', self::ROLES);
    }

    /**
     * What an administrator sets: an account signs in or it does not.
     *
     * @return array<string, array{label: string, tone: string}>
     */
    public static function statuses(OsWords $words): array
    {
        return self::choices($words, 'statuses', self::STATUSES);
    }

    /**
     * What the grid shows: also an account whose email is not confirmed yet.
     *
     * @return array<string, array{label: string, tone: string}>
     */
    public static function shownStatuses(OsWords $words): array
    {
        return self::choices($words, 'statuses', self::STATUSES + ['pending' => 'warning']);
    }

    /**
     * @param array<string, string> $tones by the choice's value
     * @return array<string, array{label: string, tone: string}>
     */
    private static function choices(OsWords $words, string $of, array $tones): array
    {
        $choices = [];
        foreach ($tones as $value => $tone) {
            $choices[$value] = ['label' => $words->say("os.users.{$of}.{$value}"), 'tone' => $tone];
        }

        return $choices;
    }
}
