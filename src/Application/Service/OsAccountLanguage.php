<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\AccountLanguageInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** The mails to an account speak what its person chose for the console, whoever asked for them. */
#[AsService]
#[SatisfiesServiceContract(of: AccountLanguageInterface::class)]
final class OsAccountLanguage implements AccountLanguageInterface
{
    #[InjectAsReadonly]
    protected OsPreferences $preferences;

    public function of(PlatformUser $user): string
    {
        return $this->preferences->chosenBy($user->getId());
    }
}
