<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * Update OS preferences: from the Settings dialog (names, language) and the shell itself.
 *
 * A member saves their own settings here; the assistant's name, the site's, is refused to them
 * in the handler (review, os#69: without it the shell's refresh put back what they chose).
 */
#[AsProtectedPayload(
    path: '/os/preferences',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class PreferencesUpdatePayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    private string $assistantName = '';

    private string $userName = '';

    private string $themeMode = '';

    private string $timezone = '';

    /** The console's language, one the site offers ('' = not in this update). */
    private string $locale = '';

    /** Active input-layout code the shell switched to ('' = not in this update). */
    private string $inputLayout = '';

    /** Chill chip activity whose remembered app changes ('' = not in this update). */
    private string $chillActivity = '';

    /** The skill to remember for that activity ('' with an activity = forget it). */
    private string $chillSkill = '';

    /**
     * Both fields are optional so the same endpoint serves the onboarding ask
     * (user name only) and the Settings dialog (either/both). The handler
     * applies whichever non-empty fields are present.
     *
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        return [];
    }

    public function getAssistantName(): string
    {
        return $this->assistantName;
    }

    public function setAssistantName(string $assistantName): void
    {
        $this->assistantName = $assistantName;
    }

    public function getUserName(): string
    {
        return $this->userName;
    }

    public function setUserName(string $userName): void
    {
        $this->userName = $userName;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): void
    {
        $this->timezone = $timezone;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getThemeMode(): string
    {
        return $this->themeMode;
    }

    public function setThemeMode(string $themeMode): void
    {
        $this->themeMode = $themeMode;
    }

    public function getInputLayout(): string
    {
        return $this->inputLayout;
    }

    public function setInputLayout(string $inputLayout): void
    {
        $this->inputLayout = $inputLayout;
    }

    public function getChillActivity(): string
    {
        return $this->chillActivity;
    }

    public function setChillActivity(string $chillActivity): void
    {
        $this->chillActivity = $chillActivity;
    }

    public function getChillSkill(): string
    {
        return $this->chillSkill;
    }

    public function setChillSkill(string $chillSkill): void
    {
        $this->chillSkill = $chillSkill;
    }
}
