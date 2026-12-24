<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\PreferencesUpdatePayload;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;

/**
 * Apply a preferences change from the Settings dialog (v0: assistant name).
 * Returns the applied preferences so the client can reflect them immediately.
 */
#[AsPayloadHandler(payload: PreferencesUpdatePayload::class, resource: ResourceResponse::class)]
final class PreferencesUpdateHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    #[InjectAsReadonly]
    protected InputLayoutStore $inputLayouts;

    public function handle(PreferencesUpdatePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $assistant = trim($payload->getAssistantName());
        $user = trim($payload->getUserName());
        $themeMode = trim($payload->getThemeMode());
        $locale = trim($payload->getLocale());
        $applied = false;
        $error = null;

        // A member saves what is theirs (name, language, theme, time zone, layout, leisure apps); the
        // assistant's name is the site's, and a member does not rename it for everyone
        // (review, os#69). Nothing in the request is applied when it asks for that.
        if ($assistant !== '' && self::isMember()) {
            return $resource
                ->setContent((string) json_encode(['ok' => false, 'error' => OsWords::ofConsole()->say('os.preferences.refused.site-name')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setHeader('Content-Type', 'application/json');
        }

        // Every value is checked before the first write: a request is applied whole or not at all (review, os#69).
        $layout = trim($payload->getInputLayout());
        $refused = $this->prefs->refusalOf($assistant, $user, $themeMode, $payload->getTimezone(), $payload->getChillActivity(), $locale)
            ?? ($layout !== '' && !in_array($layout, $this->inputLayouts->enabledCodes(), true) ? OsWords::ofConsole()->say('os.preferences.refused.layout', ['layout' => $layout]) : null);
        if ($refused !== null) {
            return $resource
                ->setContent((string) json_encode(['ok' => false, 'error' => $refused], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setHeader('Content-Type', 'application/json');
        }

        try {
            // First: the only check that reads state another request can change (the account's enabled
            // layouts). Refused here, it refuses before anything is written (review, os#69).
            if ($layout !== '') {
                $this->inputLayouts->setActive($layout);
                $applied = true;
            }
            if ($assistant !== '') {
                $this->prefs->setAssistantName($assistant);
                $applied = true;
            }
            if ($user !== '') {
                $this->prefs->setUserName($user);
                $applied = true;
            }
            if ($themeMode !== '') {
                $this->prefs->setThemeMode($themeMode);
                $applied = true;
            }
            if ($locale !== '') {
                $this->prefs->setLocale($locale);
                $applied = true;
            }
            if (trim($payload->getTimezone()) !== '') {
                $this->prefs->setTimezone($payload->getTimezone());
                $applied = true;
            }
            if (trim($payload->getChillActivity()) !== '') {
                // Empty skill = forget the remembered app for that activity.
                $this->prefs->setChillApp($payload->getChillActivity(), $payload->getChillSkill());
                $applied = true;
            }
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }

        if ($error !== null) {
            // A refusal is never an ok: what was saved before it comes back with it, to reconcile (review, os#69).
            $body = ['ok' => false, 'error' => $error] + ($applied ? $this->prefs->all() : []);
        } elseif (!$applied) {
            $body = ['ok' => false, 'error' => OsWords::ofConsole()->say('os.preferences.refused.nothing')];
        } else {
            $body = ['ok' => true] + $this->prefs->all();
        }

        return $resource
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }

    private static function isMember(): bool
    {
        $principal = AuthContextStore::getUser();

        return $principal instanceof UserPrincipal && $principal->user->getRole() === UserRole::Member;
    }
}
