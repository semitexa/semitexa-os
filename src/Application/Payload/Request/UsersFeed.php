<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Crud\Application\Payload\Request\CollectionFeed;
use Semitexa\Crud\Attribute\AsProtectedFeed;
use Semitexa\Crud\Domain\Model\FeedPaging;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Application\Ui\Form\UsersFields;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\PlatformUi\Application\Service\Field\UiFieldSet;
use Semitexa\PlatformUi\Domain\Model\Field\Field;
use Semitexa\PlatformUi\Domain\Model\Field\UiField;

/**
 * The rows of the Users grid: the accounts the signed-in person may
 * administer (an owner every site's, an admin their own site's, owners left
 * out), by platform-user's rule. The grid refreshes live when one changes.
 */
#[AsProtectedFeed(
    path: '/os/app/users/rows',
    name: 'os.users',
    model: PlatformUserResourceModel::class,
    paging: new FeedPaging(defaultPerPage: 25, perPageOptions: [25, 50, 100]),
    defaultSort: '-createdAt',
)]
final class UsersFeed extends CollectionFeed implements OsStaffSurfaceInterface
{
    /** @var list<UiField>|null the account's own, for every row of the page */
    private ?array $account = null;

    public function fields(): array
    {
        $words = OsWords::ofConsole();
        $fields = self::accountFields($words);
        foreach ($words->during(UsersExtensions::columns(...)) as [, $field]) {
            // A module's column is shown, never sorted, filtered or searched: no column of
            // platform_user holds it, so the query could not.
            $fields[] = $field->readOnly()->sortable(false)->filterable(false)->searchable(false);
        }

        return $fields;
    }

    /** One account as one row: the columns platform_user holds; the modules' are added per page. */
    public function row(object $model, UiFieldSet $fields): array
    {
        return parent::row($model, new UiFieldSet($this->account ??= self::accountFields(new OsWords())));
    }

    /** The modules' columns, one call per column for the whole page. */
    public function completeRows(array $models, array $rows): array
    {
        $ids = [];
        foreach ($models as $model) {
            $ids[] = $model instanceof PlatformUserResourceModel ? $model->id : '';
        }
        $added = OsWords::ofConsole()->during(static function () use ($ids): array {
            $added = [];
            foreach (UsersExtensions::columns() as [$column, $field]) {
                try {
                    $added[$field->name] = $column->values(array_values(array_filter($ids, static fn (string $id): bool => $id !== '')));
                } catch (\Throwable $e) {
                    UsersExtensions::failed($column, $e);
                    $added[$field->name] = [];
                }
            }

            return $added;
        });
        foreach ($added as $name => $values) {
            foreach ($ids as $i => $id) {
                $rows[$i][$name] = $values[$id] ?? null;
            }
        }

        return $rows;
    }

    /** @return list<UiField> */
    private static function accountFields(OsWords $words): array
    {
        $label = static fn (string $key): string => $words->say('os.users.' . $key);

        return [
            Field::id()->hideOnList(),
            Field::email('email')->label($label('email'))->searchable()->sortable(),
            Field::text('displayName')->label($label('name'))->searchable()->sortable(),
            Field::choice('role', UsersFields::roles($words))->label($label('role'))->filterable()->sortable(),
            Field::choice('status', UsersFields::shownStatuses($words))->label($label('status'))->filterable()->sortable(),
            Field::text('tenantId')->label($label('site'))->filterable()->sortable(),
            Field::datetime('lastLoginAt')->label($label('last-sign-in'))->sortable(),
            Field::datetime('createdAt')->label($label('created'))->sortable(),
        ];
    }

    public function query(ResourceModelQuery $query): ResourceModelQuery
    {
        $visitor = AuthContextStore::getUser();

        return UserAdministration::scope($query, $visitor instanceof UserPrincipal ? $visitor : null);
    }
}
