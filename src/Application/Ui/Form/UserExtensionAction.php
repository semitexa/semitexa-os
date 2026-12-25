<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;

/**
 * The button of a module's card action (UserCardActionInterface): which user
 * and which action are the form's signed props. The visitor must see the user
 * and be offered the action again here; the action's run() decides the rest,
 * and answers in the console's language, as the request speaks it meanwhile.
 */
#[AsService]
#[ExecutionScoped]
#[AsFormSubmitAction(self::NAME)]
final class UserExtensionAction implements UiFormSubmitActionInterface
{
    public const NAME = 'os.users.action';

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** A form posts to platform-ui's own route, which is part of no app: the site's answer about Users is asked here. */
    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    public function name(): string
    {
        return self::NAME;
    }

    public function handle(UiFormSubmitActionContext $context): UiFormSubmitActionResult
    {
        $words = OsWords::ofConsole();
        if (!$this->access->opens(UsersAppPayload::class)) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.closed'));
        }
        $visitor = AuthContextStore::getUser();
        $visitor = $visitor instanceof UserPrincipal ? $visitor : null;
        $id = is_string($context->props['userId'] ?? null) ? $context->props['userId'] : '';
        $name = is_string($context->props['userAction'] ?? null) ? $context->props['userAction'] : '';
        $user = $id !== '' ? $this->users->findById($id) : null;
        if ($visitor === null || $user === null || !UserAdministration::maySee($visitor, $user->getRole()->value, $user->getTenantId())) {
            return UiFormSubmitActionResult::rejected($words->why(AccountRefusal::NoSuchUser));
        }
        $action = UsersExtensions::action($name);
        if ($action === null) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.action-gone'));
        }
        try {
            return $words->during(static fn (): ?UiFormSubmitActionResult => $action->offers($user, $visitor) ? $action->run($user, $visitor) : null)
                ?? UiFormSubmitActionResult::rejected($words->say('os.users.said.action-closed'));
        } catch (\Throwable $e) {
            UsersExtensions::failed($action, $e);

            return UiFormSubmitActionResult::rejected($words->say('os.users.said.action-failed'));
        }
    }
}
