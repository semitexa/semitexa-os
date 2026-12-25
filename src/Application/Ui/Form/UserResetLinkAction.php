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
use Semitexa\Platform\User\Application\Service\PasswordResetService;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;

/**
 * "Send password reset link" on a user card: a link to the user's own
 * address, by the same service and limits as the "forgot password" form.
 * The administrator never sees the link. Only someone who may change this
 * user sends one.
 */
#[AsService]
#[ExecutionScoped]
#[AsFormSubmitAction(self::NAME)]
final class UserResetLinkAction implements UiFormSubmitActionInterface
{
    public const NAME = 'os.users.reset-link';

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** A form posts to platform-ui's own route, which is part of no app: the site's answer about Users is asked here. */
    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    #[InjectAsReadonly]
    protected PasswordResetService $resets;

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
        $user = $id !== '' ? $this->users->findById($id) : null;
        if ($user === null || !UserAdministration::maySee($visitor, $user->getRole()->value, $user->getTenantId())) {
            return UiFormSubmitActionResult::rejected($words->why(AccountRefusal::NoSuchUser));
        }
        $refusal = UserAdministration::whyNot(
            $visitor,
            ['id' => $user->getId(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value, 'tenantId' => $user->getTenantId()],
            null,
            null,
        );
        if ($refusal !== []) {
            return UiFormSubmitActionResult::rejected($words->why(reset($refusal)));
        }
        // The service answers alike for every address, sent or not: what the card shows can be said here.
        if (!$user->getStatus()->canAuthenticate()) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.link-for-active'));
        }
        try {
            $this->resets->request($user->getEmail(), $user->getTenantId());
        } catch (\LogicException) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.link-no-mailer'));
        }

        return UiFormSubmitActionResult::accepted($words->say('os.users.said.link-requested'));
    }
}
