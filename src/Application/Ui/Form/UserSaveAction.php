<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\DisabledAccount;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\PlatformUi\Application\Service\Field\UiFieldSet;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormFieldsInterface;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;
use Semitexa\PlatformUi\Domain\Model\Field\Field;

/**
 * Save on a user card: a name, an email, a role and whether the account may sign in.
 * Which user is the form's signed prop, never a value the browser sends; who
 * may change what is platform-user's rule (UserAdministration), asked again
 * here whatever the page showed.
 */
#[AsService]
#[ExecutionScoped]
#[AsFormSubmitAction(self::NAME)]
final class UserSaveAction implements UiFormSubmitActionInterface, UiFormFieldsInterface
{
    public const NAME = 'os.users.save';

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** A form posts to platform-ui's own route, which is part of no app: the site's answer about Users is asked here. */
    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    #[InjectAsReadonly]
    protected DisabledAccount $disabled;

    #[InjectAsReadonly]
    protected AccountEmail $emails;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    public function name(): string
    {
        return self::NAME;
    }

    public function fields(): array
    {
        $words = OsWords::ofConsole();

        return [
            Field::text('displayName')->label($words->say('os.users.name'))->rule(['maxLength', 255]),
            Field::email('email')->label($words->say('os.users.email'))->rule(['maxLength', 255])
                ->help($words->say('os.users.email-help')),
            Field::choice('role', UsersFields::roles($words))->label($words->say('os.users.role'))->required(),
            // Not required: an account whose email is not confirmed is neither, and stays so until one is chosen.
            Field::choice('status', UsersFields::statuses($words))->label($words->say('os.users.status'))
                ->help($words->say('os.users.status-help')),
        ];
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

        $values = (new UiFieldSet($this->fields()))->cast($context->values);
        $name = is_string($values['displayName'] ?? null) ? trim($values['displayName']) : $user->getDisplayName();
        $email = PlatformUserRepository::normalizeEmail(is_string($values['email'] ?? null) ? $values['email'] : $user->getEmail());
        $role = UserRole::tryFrom(is_string($values['role'] ?? null) ? $values['role'] : '') ?? $user->getRole();
        $status = UserStatus::tryFrom(is_string($values['status'] ?? null) ? $values['status'] : '') ?? $user->getStatus();

        // The card may be old: what it shows of an email, a role or a status someone changed since is not a request to change it back.
        if ($email !== $user->getEmail() && ($context->props['shownEmail'] ?? null) !== $user->getEmail()) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.email-changed'));
        }
        if (($role !== $user->getRole() && ($context->props['shownRole'] ?? null) !== $user->getRole()->value)
            || ($status !== $user->getStatus() && ($context->props['shownStatus'] ?? null) !== $user->getStatus()->value)) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.role-changed'));
        }

        $refusal = UserAdministration::whyNot(
            $visitor,
            ['id' => $user->getId(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value, 'tenantId' => $user->getTenantId()],
            $role->value,
            $status->value,
        );
        if ($email !== $user->getEmail() && $refusal === [] && ($why = AccountEmail::whyNot($visitor, $user)) !== null) {
            $refusal = ['email' => $why];
        }
        if ($refusal !== []) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.not-saved'))->withFieldErrors(array_map($words->why(...), $refusal));
        }

        $changed = $user;
        if ($name !== $user->getDisplayName()) {
            $changed = $changed->withDisplayName($name);
        }
        if ($role !== $user->getRole()) {
            $changed = $changed->withRole($role);
        }
        if ($changed === $user && $status === $user->getStatus() && $email === $user->getEmail()) {
            return UiFormSubmitActionResult::accepted($words->say('os.users.said.nothing-to-change'));
        }
        // Before letting the account back in: nothing but its status refuses what it had, when it was switched off some other way.
        if ($status !== $user->getStatus() && $status->canAuthenticate() && !$this->ended($user, $this->disabled->beforeLettingIn(...))) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.not-let-in'));
        }
        try {
            if ($email === $user->getEmail()) {
                $this->users->update($status !== $user->getStatus() ? $changed->withStatus($status) : $changed);
            } else {
                // Two writes, since a status is never stored with an email: one refused takes the other back. Ended
                // by the database (another account stored at once), both are run again: nested, neither can be alone.
                $this->orm->getTransactionManager()->runWithRetry(function () use ($changed, $email, $visitor, $status, $user): void {
                    $stored = $this->emails->change($changed, $email, $visitor, new \DateTimeImmutable());
                    if ($status !== $user->getStatus()) {
                        $this->users->update($stored->withStatus($status));
                    }
                });
            }
        } catch (EmailChangeRefusedException $e) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.not-saved'))->withFieldErrors(['email' => $words->why($e->why)]);
        } catch (StaleAggregateException) {
            return UiFormSubmitActionResult::rejected($words->say('os.users.said.changed-meanwhile'));
        }
        // Saved whatever comes of it: the account is off, and what could not be ended is tried again before it is let in.
        if ($status !== $user->getStatus() && !$status->canAuthenticate()) {
            $this->ended($user, $this->disabled->switchedOff(...));
        }

        $saved = UiFormSubmitActionResult::accepted($words->say('os.users.said.saved'));

        // The card names the email, role and status it shows, so a page showing the old ones is loaded again.
        return $email === $user->getEmail() && $role === $user->getRole() && $status === $user->getStatus()
            ? $saved
            : $saved->redirectingTo('/os/app/users?ref=' . rawurlencode($user->getId()));
    }

    /** @param \Closure(PlatformUser, \DateTimeImmutable): void $end */
    private function ended(PlatformUser $user, \Closure $end): bool
    {
        try {
            $end($user, new \DateTimeImmutable());

            return true;
        } catch (\Throwable $e) {
            // The first failure only, where several of its parts could not be ended. The card tells of it when the account
            // is being let in, and nobody but the log when it is switched off: "Saved." is true then, and its status refuses the rest.
            StaticLoggerBridge::error('os', 'Not all that a switched-off account had could be ended', ['user' => $user->getId(), 'error' => $e::class . ': ' . $e->getMessage()]);

            return false;
        }
    }
}
