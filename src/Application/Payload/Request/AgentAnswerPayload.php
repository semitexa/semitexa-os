<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;

/**
 * The person's answer to an application that asked to work as them ({@see AgentAskPayload}), from the desktop's dialog.
 * Whoever may not connect it closes the dialog, goes back to the application with a no, or signs in with another account.
 */
#[RateLimit(30, 60, by: RateLimitKey::User)]
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: self::PATH,
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class AgentAnswerPayload implements OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    public const string PATH = '/os/agent';

    public const string ALLOW = 'allow';

    /** A no that the application is told. */
    public const string DENY = 'deny';

    /** A no that stays here. */
    public const string CLOSE = 'close';

    public const string SWITCH = 'switch';

    private string $asked = '';

    private string $answer = '';

    /** Which request is answered: one that came since, in another tab, is not. */
    public function getAsked(): string
    {
        return $this->asked;
    }

    public function setAsked(string $asked): void
    {
        $this->asked = trim($asked);
    }

    public function isAllowed(): bool
    {
        return $this->answer === self::ALLOW;
    }

    public function isClosed(): bool
    {
        return $this->answer === self::CLOSE;
    }

    public function isSwitch(): bool
    {
        return $this->answer === self::SWITCH;
    }

    public function setAnswer(string $answer): void
    {
        $this->answer = $answer;
    }
}
