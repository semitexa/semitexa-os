<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

/** The choices the Users grid and the user card show, in one place. */
final class UsersFields
{
    public const ROLES = [
        'owner' => ['label' => 'Owner', 'tone' => 'danger'],
        'admin' => ['label' => 'Admin', 'tone' => 'warning'],
        'editor' => ['label' => 'Editor', 'tone' => 'neutral'],
        'member' => ['label' => 'Member', 'tone' => 'neutral'],
    ];

    /** What an administrator sets: an account signs in or it does not. */
    public const STATUSES = [
        'active' => ['label' => 'Active', 'tone' => 'success'],
        'disabled' => ['label' => 'Disabled', 'tone' => 'neutral'],
    ];

    /** What the grid shows: also an account whose email is not confirmed yet. */
    public const SHOWN_STATUSES = self::STATUSES + [
        'pending' => ['label' => 'Pending', 'tone' => 'warning'],
    ];
}
