<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\OsAccountAccess;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** A token made in the console names an account of platform-user, whatever sign-in the application has of its own. */
final class OsAccountAccessTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string ANNA = '01a2b000-0000-7000-8000-00000000000a';

    #[Test]
    #[TestWith([UserStatus::Active, 'museum', true])]
    #[TestWith([UserStatus::Active, 'library', false])]
    #[TestWith([UserStatus::Disabled, 'museum', false])]
    #[TestWith([UserStatus::Pending, 'museum', false])]
    public function an_account_acts_on_its_own_site_while_it_may_sign_in(UserStatus $status, string $site, bool $may): void
    {
        self::assertSame($may, $this->access($status)->mayAct(self::ANNA, $site));
    }

    /** The application's own provider is asked of these, as it is without the console. */
    #[Test]
    #[TestWith(['01a2b000-0000-7000-8000-00000000000b'])]
    #[TestWith(['42'])]
    #[TestWith([self::ANNA . "\n"])]
    public function an_id_of_no_account_of_the_console_is_left_to_the_application(string $id): void
    {
        self::assertNull($this->access(UserStatus::Active)->mayAct($id, 'museum'));
    }

    private function access(UserStatus $status): OsAccountAccess
    {
        $anna = new PlatformUser(id: self::ANNA, email: 'anna@example.com', passwordHash: 'x', tenantId: 'museum', status: $status);
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(static fn (string $id): ?PlatformUser => match (true) {
            $id === self::ANNA => $anna,
            strlen(str_replace('-', '', $id)) === 32 => null,
            default => throw new \InvalidArgumentException("Invalid UUID string: '{$id}'"), // as the ORM does
        });

        return $this->createWithDependencies(OsAccountAccess::class, ['users' => $users]);
    }
}
