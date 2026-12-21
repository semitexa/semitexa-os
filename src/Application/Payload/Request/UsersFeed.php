<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Crud\Application\Payload\Request\CollectionFeed;
use Semitexa\Crud\Attribute\AsCollectionFeed;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Os\Application\Ui\Form\UsersFields;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\PlatformUi\Domain\Model\Field\Field;

/**
 * The rows of the Users grid: the accounts the signed-in person may
 * administer (an owner every site's, an admin their own site's, owners left
 * out), by platform-user's rule. The grid refreshes live when one changes.
 */
#[AsCollectionFeed(
    path: '/os/app/users/rows',
    name: 'os.users',
    model: PlatformUserResourceModel::class,
    defaultPerPage: 25,
    perPageOptions: [25, 50, 100],
    defaultSort: '-createdAt',
)]
final class UsersFeed extends CollectionFeed implements OsStaffSurfaceInterface
{
    public function fields(): array
    {
        return [
            Field::id()->hideOnList(),
            Field::email('email')->searchable()->sortable(),
            Field::text('displayName')->label('Name')->searchable()->sortable(),
            Field::choice('role', UsersFields::ROLES)->filterable()->sortable(),
            Field::choice('status', UsersFields::SHOWN_STATUSES)->filterable()->sortable(),
            Field::text('tenantId')->label('Site')->filterable()->sortable(),
            Field::datetime('lastLoginAt')->label('Last sign-in')->sortable(),
            Field::datetime('createdAt')->label('Created')->sortable(),
        ];
    }

    public function query(ResourceModelQuery $query): ResourceModelQuery
    {
        $visitor = AuthContextStore::getUser();

        return UserAdministration::scope($query, $visitor instanceof UserPrincipal ? $visitor : null);
    }
}
