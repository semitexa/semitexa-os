<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Application\Service\SkillRegistry;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Core\Tool\UnknownAppException;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;
use Semitexa\Os\Domain\Contract\OsSurfaceSkillInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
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
 *
 * What the site says about an app comes first ({@see CurrentAppAccess}, the
 * one platform-user's route gate asks): an app that is off, or restricted and
 * not granted to this person, is not offered, and no answer of the site opens
 * what the role does not.
 */
#[AsService]
final class OsConsoleAccess
{
    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** The routes, to tell which payload a window's entry opens. */
    #[InjectAsReadonly]
    protected AttributeDiscovery $routes;

    #[InjectAsReadonly]
    protected CurrentAppAccess $apps;

    /** @var array<string, class-string>|null */
    #[WorkerState('The class of each skill that is a console command, by command name: derived from code, read once per worker; holds no request data.')]
    private static ?array $commandClasses = null;

    /** @param class-string $surface */
    public function opens(string $surface): bool
    {
        return $this->siteLets($surface, $this->pathOf($surface)) && $this->roleOpens($surface);
    }

    /** @param class-string $surface */
    private function roleOpens(string $surface): bool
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
        if ($class === '' || !class_exists($class)) {
            return true;
        }
        // The route's own path, as the gate reads it: '/os/webapp/{id}', not the address asked for.
        $template = is_string($route['path'] ?? null) ? $route['path'] : null;

        return $this->siteLets($class, $template) && (!is_a($class, OsSurfacePayloadInterface::class, true) || $this->roleOpens($class));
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
        return $manifest->without(fn (SkillEntry $skill): bool => !$this->offers($skill));
    }

    /**
     * $manifest as what may run in $scope: {@see narrow()}ed, except that an unrestricted one
     * with nobody signed in is the machine's owner's (or the planner's warm-up) and stays whole.
     * Whoever did sign in there is themselves, as at the gate: the assistant ran for them the
     * skills of an app the site refuses them (review, os#72). A language the console does not have
     * is no question of who asks.
     */
    public function narrowFor(SkillScope $scope, ScopedSkillManifest $manifest): ScopedSkillManifest
    {
        return !$scope->unrestricted || AuthContextStore::getUser() !== null ? $this->narrow($manifest)
            : $manifest->without(static fn (SkillEntry $skill): bool => self::hasNoChoice(self::classOf($skill)));
    }

    /**
     * Whether $skill is one this person is offered: the one rule behind
     * {@see narrow()}, for code that holds a single skill (the dialog opener).
     */
    public function offers(SkillEntry $skill): bool
    {
        $class = self::classOf($skill);
        if ($class !== null && !$this->siteLets($class, null)) {
            return false;
        }
        if (self::hasNoChoice($class)) {
            return false;
        }
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return true;
        }

        return !$this->refusesAudience($skill) && !$this->refusesWindow($skill) && !$this->refusesSurface($skill);
    }

    /** The language switch with nothing to switch to: the assistant would offer a language the site does not have. */
    private static function hasNoChoice(?string $skillClass): bool
    {
        return $skillClass === SetLocaleSkill::class && count(OsLanguages::available()) < 2;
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

    /**
     * What the site says to this person about the app $class is part of. No app's class is not the
     * site's to refuse; one whose app the catalog cannot vouch for is refused, as the gate does.
     *
     * @param class-string $class
     */
    private function siteLets(string $class, ?string $path): bool
    {
        if (!isset($this->apps)) {
            return true;
        }
        try {
            $app = CurrentAppAccess::catalog()->appOf($class, $path);
        } catch (UnknownAppException) {
            return false;
        }

        return $app === null || $this->apps->decide($app, $this->person()) !== AppAccessDecision::Refused;
    }

    /** Who the gate would see: with sign-in off and nobody signed in, the person at the machine. */
    private function person(): ?AuthenticatableInterface
    {
        return AuthContextStore::getUser() ?? (!isset($this->policy) || !$this->policy->isRequired() ? new OsDesktopPrincipal() : null);
    }

    /** @param class-string $surface */
    private function pathOf(string $surface): ?string
    {
        foreach (isset($this->routes) ? $this->routes->getRoutes() : [] as $route) {
            if (($route['class'] ?? null) === $surface && is_string($route['path'] ?? null)) {
                return $route['path'];
            }
        }

        return null;
    }

    /**
     * The class behind a skill. A console command's entry names only the command.
     *
     * @return class-string|null
     */
    private static function classOf(SkillEntry $skill): ?string
    {
        if ($skill->skillClass !== null) {
            return class_exists($skill->skillClass) ? $skill->skillClass : null;
        }
        if (self::$commandClasses === null) {
            $found = [];
            foreach (SkillRegistry::skillClasses(new ClassDiscovery()) as $class) {
                foreach ((new \ReflectionClass($class))->getAttributes(AsCommand::class) as $command) {
                    $found[$command->newInstance()->name] = $class;
                }
            }
            self::$commandClasses = $found;
        }

        return self::$commandClasses[$skill->sourceCommand ?? ''] ?? null;
    }
}
