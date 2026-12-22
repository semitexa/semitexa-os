<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract\Users;

use Semitexa\PlatformUi\Domain\Model\Field\UiField;

/** A read-only column a module adds to the Users grid ({@see \Semitexa\Os\Attribute\AsUsersExtension}). */
interface UsersColumnInterface
{
    /** The column: its name is unique among the grid's fields; it is shown, never sorted, filtered or searched. */
    public function column(): UiField;

    /**
     * The column's value for each user of one page, in one call for the page.
     *
     * @param list<string> $userIds
     * @return array<string, scalar|null> user id => value; a user left out shows nothing
     */
    public function values(array $userIds): array;
}
