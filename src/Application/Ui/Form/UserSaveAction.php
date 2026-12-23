<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Ui\Form;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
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
    protected SignInRegistry $signIns;

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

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
        return [
            Field::text('displayName')->label('Name')->rule(['maxLength', 255]),
            Field::email('email')->label('Email')->rule(['maxLength', 255])
                ->help('What they sign in with. Reset links sent to the old address stop working.'),
            Field::choice('role', UsersFields::ROLES)->required(),
            // Not required: an account whose email is not confirmed is neither, and stays so until one is chosen.
            Field::choice('status', UsersFields::STATUSES)
                ->help('A disabled account cannot sign in; it is signed out everywhere.'),
        ];
    }

    public function handle(UiFormSubmitActionContext $context): UiFormSubmitActionResult
    {
        if (!$this->access->opens(UsersAppPayload::class)) {
            return UiFormSubmitActionResult::rejected('Users is not open to your account.');
        }
        $visitor = AuthContextStore::getUser();
        $visitor = $visitor instanceof UserPrincipal ? $visitor : null;
        $id = is_string($context->props['userId'] ?? null) ? $context->props['userId'] : '';
        $user = $id !== '' ? $this->users->findById($id) : null;
        if ($user === null || !UserAdministration::maySee($visitor, $user->getRole()->value, $user->getTenantId())) {
            return UiFormSubmitActionResult::rejected('There is no such user.');
        }

        $values = (new UiFieldSet($this->fields()))->cast($context->values);
        $name = is_string($values['displayName'] ?? null) ? trim($values['displayName']) : $user->getDisplayName();
        $email = PlatformUserRepository::normalizeEmail(is_string($values['email'] ?? null) ? $values['email'] : $user->getEmail());
        $role = UserRole::tryFrom(is_string($values['role'] ?? null) ? $values['role'] : '') ?? $user->getRole();
        $status = UserStatus::tryFrom(is_string($values['status'] ?? null) ? $values['status'] : '') ?? $user->getStatus();

        // The card may be old: what it shows of an email, a role or a status someone changed since is not a request to change it back.
        if ($email !== $user->getEmail() && ($context->props['shownEmail'] ?? null) !== $user->getEmail()) {
            return UiFormSubmitActionResult::rejected('Not saved: the email was changed since this card was opened. Reopen the card and try again.');
        }
        if (($role !== $user->getRole() && ($context->props['shownRole'] ?? null) !== $user->getRole()->value)
            || ($status !== $user->getStatus() && ($context->props['shownStatus'] ?? null) !== $user->getStatus()->value)) {
            return UiFormSubmitActionResult::rejected('Not saved: the role or status was changed since this card was opened. Reopen the card and try again.');
        }

        $refusal = UserAdministration::refusal(
            $visitor,
            ['id' => $user->getId(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value, 'tenantId' => $user->getTenantId()],
            $role->value,
            $status->value,
        );
        if ($refusal !== []) {
            return UiFormSubmitActionResult::rejected('Not saved.')->withFieldErrors($refusal);
        }

        $refusal = $email === $user->getEmail() ? null : AccountEmail::refusal($visitor, $user);
        if ($refusal !== null) {
            return UiFormSubmitActionResult::rejected('Not saved.')->withFieldErrors(['email' => $refusal]);
        }

        $changed = $user;
        if ($name !== $user->getDisplayName()) {
            $changed = $changed->withDisplayName($name);
        }
        if ($role !== $user->getRole()) {
            $changed = $changed->withRole($role);
        }
        if ($changed === $user && $status === $user->getStatus() && $email === $user->getEmail()) {
            return UiFormSubmitActionResult::accepted('Nothing to change.');
        }
        try {
            // Before letting the account back in: no request need have come while it was off to end them.
            if ($status !== $user->getStatus() && $status->canAuthenticate()) {
                $this->endAllOf($user);
            }
            if ($email === $user->getEmail()) {
                $this->users->update($status !== $user->getStatus() ? $changed->withStatus($status) : $changed);
            } else {
                // Two writes, since a status is never stored with an email: one refused takes the other back.
                $this->orm->getTransactionManager()->run(function () use ($changed, $email, $visitor, $status, $user): void {
                    $stored = $this->emails->change($changed, $email, $visitor, new \DateTimeImmutable());
                    if ($status !== $user->getStatus()) {
                        $this->users->update($stored->withStatus($status));
                    }
                });
            }
            if ($status !== $user->getStatus() && !$status->canAuthenticate()) {
                $this->endAllOf($user);
            }
        } catch (EmailChangeRefusedException $e) {
            return UiFormSubmitActionResult::rejected('Not saved.')->withFieldErrors(['email' => $e->getMessage()]);
        } catch (StaleAggregateException) {
            return UiFormSubmitActionResult::rejected('Someone changed this user meanwhile: reopen the card and try again.');
        }

        $saved = UiFormSubmitActionResult::accepted('Saved.');

        // The card names the email, role and status it shows, so a page showing the old ones is loaded again.
        return $email === $user->getEmail() && $role === $user->getRole() && $status === $user->getStatus()
            ? $saved
            : $saved->redirectingTo('/os/app/users?ref=' . rawurlencode($user->getId()));
    }

    /** Every session of the account and every owner acting as it, for good. */
    private function endAllOf(PlatformUser $user): void
    {
        $now = new \DateTimeImmutable();
        $this->signIns->endAll($user->getId(), SignInRegistry::ENDED_DISABLED, $now);
        $this->acts->endAllAs($user->getId(), ActingAsUser::ENDED_DISABLED, $now);
    }
}
