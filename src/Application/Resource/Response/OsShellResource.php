<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/**
 * Renders the OS shell page. Carries a small amount of boot context — the
 * available skills and the active LLM provider — so the shell can show what it
 * is capable of before the first intent is ever typed (the "State Snapshot"
 * idea, in its thinnest v0 form).
 */
#[AsResource(handle: 'os-shell', template: '@project-layouts-Os/shell.html.twig')]
final class OsShellResource extends HtmlResponse implements ResourceInterface
{
    /**
     * @param list<array{name: string, summary: string, risk: string}> $skills
     */
    public function withSkills(array $skills): static
    {
        return $this->with('skills', $skills);
    }

    /**
     * @param bool $local whether the model runs on this machine. The shell said
     *        "Local LLM deployment" unconditionally, which is a claim about
     *        where a person's words go — false on remote Ollama and false on
     *        Gemini. It is now stated only when it is true.
     */
    public function withProvider(string $name, string $model, bool $healthy, bool $local = false): static
    {
        return $this
            ->with('providerName', $name)
            ->with('providerModel', $model)
            ->with('providerHealthy', $healthy)
            ->with('providerLocal', $local);
    }

    /**
     * Which optional surfaces this install actually has.
     *
     * The shell ships in semitexa/os and some of what it offers lives in
     * packages a project need not install — semitexa/webapps is not a
     * dependency of this package and is not in ultimate. Without this the shell
     * polls a route that is not there, swallows the 404, and still tells the
     * person to ask for a capability the install does not have.
     *
     * @param array<string, bool> $features
     */
    public function withFeatures(array $features): static
    {
        return $this->with('features', $features);
    }

    /** The name the user calls their assistant (defaults to Solomiia). */
    public function withAssistantName(string $name): static
    {
        return $this->with('assistantName', $name);
    }

    /** Whose page this is ({@see \Semitexa\Os\Application\Service\OsPersonalSetting::mark()}): what the shell keeps over a sign-in is given back to them alone. */
    public function withAccount(string $mark): static
    {
        return $this->with('account', $mark);
    }

    /**
     * As whom the person is signed in, and where signing out is posted to. Null where the console asks for no sign-in, also
     * for one whose session is older than that. Null as well for one who acts as a user: the bar that says so has the way
     * out of that account.
     */
    public function withSignedIn(?UserPrincipal $principal, OsAuthPolicy $policy): static
    {
        $leaves = $principal !== null && !$principal->isActedAs() && $policy->isRequired();

        return $this->with('signedIn', $leaves ? ['as' => $principal->user->getEmail(), 'out' => $policy->logoutPath()] : null);
    }

    /** The user's own name, or '' when unknown (triggers onboarding). */
    public function withUserName(string $name): static
    {
        return $this->with('userName', $name);
    }

    /**
     * The OS interface locale and the resolved UI string bundle for it
     * (key => translated text, keys without the os.shell. prefix) — the shell's
     * t() helper reads these from the boot payload, with inline English
     * literals as the fallback.
     *
     * @param array<string, string> $strings
     * @param string $lang the language those strings really are in, for the page's own `lang`:
     *        English where the console has none in $locale
     */
    public function withLocale(string $locale, array $strings, string $lang = 'en'): static
    {
        return $this
            ->with('locale', $locale)
            ->with('strings', $strings)
            ->with('lang', $lang);
    }

    /**
     * The input-layout state: enabled layouts (with keymaps), the active code,
     * and the switch hotkey — the shell's layout switcher and keydown remapper
     * boot from this and stay in sync via the preferences poll.
     *
     * @param array<string, mixed> $state see InputLayoutStore::state()
     */
    public function withInputLayouts(array $state): static
    {
        return $this->with('inputLayouts', $state);
    }

    /** The app the site opens on arrival, when this person's list holds it; null for none. */
    public function withHomeApp(?string $app): static
    {
        return $this->with('homeApp', $app ?? '');
    }

    /**
     * The install's declared window-hosting mode ('web' | 'os') and the local
     * bridge URL used to raise real native windows in OS mode. The shell treats
     * these as a *capability gate*; it still probes at runtime before promoting.
     */

    public function withWindowMode(string $mode, string $bridgeUrl): static
    {
        return $this
            ->with('windowMode', $mode)
            ->with('bridgeUrl', $bridgeUrl);
    }

    /**
     * An application waiting for this person's word, or why one was refused.
     *
     * @param array<string, mixed>|null $asked
     * @param OsWords $words what the dialog around it says
     */
    public function withAgentRequest(?array $asked, OsWords $words = new OsWords()): static
    {
        if ($asked !== null) {
            $client = $asked['client'] ?? null;
            $asked['words'] = $words->under('os.agent.', ['client' => is_string($client) ? $client : '']);
        }

        return $this->with('agentRequest', $asked);
    }
}
