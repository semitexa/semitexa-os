<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;

/**
 * "Revoke" next to an agent on a user card: the token an owner gave their agent while signed in as
 * this user stops at once. Only an owner, and any of them.
 */
#[AsService]
#[ExecutionScoped]
#[AsFormSubmitAction(self::NAME)]
final class UserAgentRevokeAction implements UiFormSubmitActionInterface
{
    public const NAME = 'os.users.agent-revoke';

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** A form posts to platform-ui's own route, which is part of no app: the site's answer about Users is asked here. */
    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    public function name(): string
    {
        return self::NAME;
    }

    public function handle(UiFormSubmitActionContext $context): UiFormSubmitActionResult
    {
        $words = OsWords::ofConsole();
        $visitor = AuthContextStore::getUser();
        if (!$this->access->opens(UsersAppPayload::class) || !$visitor instanceof UserPrincipal || !$visitor->isOwner()) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.only-owners-revoke'));
        }
        $id = is_string($context->props['userId'] ?? null) ? $context->props['userId'] : '';
        $token = is_string($context->props['tokenId'] ?? null) ? $context->props['tokenId'] : '';
        $user = $id !== '' ? $this->users->findById($id) : null;
        if ($user === null || !$this->tokens->revokeAgent($user, $token)) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.no-such-agent'));
        }

        return UiFormSubmitActionResult::accepted($words->say('os.users.said.revoked'))->redirectingTo('/os/app/users?ref=' . rawurlencode($user->getId()));
    }
}
