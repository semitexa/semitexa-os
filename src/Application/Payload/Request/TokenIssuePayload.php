<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;

/**
 * Create a personal access token for your own agent (tk-osbase-mcp-acts-as-member). The token
 * works on the MCP endpoint only, as this account, on this site; it is shown once.
 */
#[RateLimit(10, 3600, by: RateLimitKey::User)]
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/tokens',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class TokenIssuePayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    public const int NAME_MAX = 60;

    private string $name = '';

    /** How long it works; the service says which are allowed, and what none means. */
    private ?int $days = null;

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        if ($this->name === '') {
            return ['name' => [OsWords::ofConsole()->say('os.settings.refused.token-without-name')]];
        }
        if (mb_strlen($this->name) > self::NAME_MAX) {
            return ['name' => [OsWords::ofConsole()->say('os.settings.refused.long-token-name', ['max' => self::NAME_MAX])]];
        }

        return [];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = trim($name);
    }

    public function getDays(): ?int
    {
        return $this->days;
    }

    public function setDays(?int $days): void
    {
        $this->days = $days;
    }
}
