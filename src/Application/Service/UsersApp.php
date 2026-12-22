<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The Users app: every account an owner or an admin may administer, as a
 * live grid, and each one's card in its own window (`/os/app/users?ref=<id>`).
 * Identity + entry only; the window is rendered by `/os/app/users`, and who
 * sees whom is semitexa/platform-user's rule (UserAdministration).
 */
#[AsApp(
    name: 'Users',
    title: 'Users',
    entry: '/os/app/users',
    icon: 'users',
    summary: 'Open Users to see the accounts of the sites you administer, and open one to change its name, role or status.',
    useWhen: 'The user asks about users, accounts, customers or members: who signed up, who is switched off, changing someone\'s role.',
)]
final class UsersApp
{
}
