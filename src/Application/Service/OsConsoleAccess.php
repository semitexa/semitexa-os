<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;
use Semitexa\Os\Domain\Contract\OsSurfaceSkillInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\User\Auth\UserPrincipal;

/**
 * Whether the person of the running request opens a console surface, asked
 * from code that is about to send them to one: a skill that opens a window.
 * The open-web-app skill added an editor's site to the site's list and opened
 * a window the gate then refused.
 *
 * The role rule is the gate's ({@see OsAdminGate::roleOpens()}). Sign-in off
 * opens everything, as the gate does; a request with no console user opens
 * nothing.
 */
#[AsService]
final class OsConsoleAccess
{
    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** The routes, to tell which payload a window's entry opens. */
    #[InjectAsReadonly]
    protected AttributeDiscovery $routes;

    /** @param class-string $surface */
    public function opens(string $surface): bool
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return true;
        }

        $principal = AuthContextStore::getUser();

        return $principal instanceof UserPrincipal && OsAdminGate::roleOpens($principal->user->getRole(), $surface);
    }

    /**
     * Whether the window at $entry opens for this person: the gate's rule on
     * the payload its route serves. An entry that is not a console surface
     * (or no route) is not the gate's to refuse.
     */
    public function opensEntry(string $entry): bool
    {
        $path = parse_url($entry, PHP_URL_PATH);
        $route = isset($this->routes) && is_string($path) && $path !== '' ? $this->routes->findRoute($path, 'GET') : null;
        $class = is_array($route) && is_string($route['class'] ?? null) ? $route['class'] : '';

        return $class === '' || !is_a($class, OsSurfacePayloadInterface::class, true) || $this->opens($class);
    }

    /**
     * $manifest without what this person would be refused: an editor was
     * offered Prompts, by the shell, the planner and the dialog opener, and
     * the window then answered 403. A chat skill that ends in a refused
     * surface ({@see OsSurfaceSkillInterface}) goes the same way; one that
     * declares none stays.
     */
    public function narrow(ScopedSkillManifest $manifest): ScopedSkillManifest
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return $manifest;
        }

        return $manifest->without(fn (SkillEntry $skill): bool => !$this->offers($skill));
    }

    /**
     * Whether $skill is one this person is offered: the one rule behind
     * {@see narrow()}, for code that holds a single skill (the dialog opener).
     */
    public function offers(SkillEntry $skill): bool
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return true;
        }

        return !$this->refusesAudience($skill) && !$this->refusesWindow($skill) && !$this->refusesSurface($skill);
    }

    /**
     * Whether the person of the running request is the site's staff. Sign-in
     * off is the operator at their own machine. With sign-in required, a
     * request whose user was not read (the shell is a public route, and an
     * auth handler that throws leaves a guest) is not staff: it reads as a
     * member, never as staff (Fable, app-audience).
     */
    public function isStaff(): bool
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return true;
        }
        $principal = AuthContextStore::getUser();

        return $principal instanceof UserPrincipal && $principal->user->getRole()->isStaff();
    }

    /**
     * A member (signed in, not the site's staff) is offered only what says it
     * is for members too ({@see ToolAudience}). A skill with no class to ask,
     * a command, says nothing, and nothing said is staff.
     */
    private function refusesAudience(SkillEntry $skill): bool
    {
        if ($this->isStaff()) {
            return false;
        }

        return !is_string($skill->skillClass) || ToolAudience::of($skill->skillClass) !== ToolAudience::Members;
    }

    private function refusesWindow(SkillEntry $skill): bool
    {
        return $skill->isUi() && is_string($skill->entry) && $skill->entry !== '' && !$this->opensEntry($skill->entry);
    }

    private function refusesSurface(SkillEntry $skill): bool
    {
        $class = $skill->skillClass;

        return is_string($class) && is_a($class, OsSurfaceSkillInterface::class, true) && !$this->opens($class::surface());
    }
}
