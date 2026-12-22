<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Os\Application\Payload\Request\OpenDialogPayload;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;

/**
 * Opens a UI-skill as a dialog window: resolves its title/icon/entry from the
 * live manifest (rejecting non-UI skills), records it in {@see OpenDialogStore},
 * and returns the dialog descriptor for Focus to render.
 */
#[AsPayloadHandler(payload: OpenDialogPayload::class, resource: ResourceResponse::class)]
final class OpenDialogHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OpenDialogStore $dialogs;

    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected GraphStoreInterface $graph;

    #[InjectAsReadonly]
    protected OsSkillScope $skillScope;

    #[InjectAsReadonly]
    protected TenantSkillScope $skills;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    public function handle(OpenDialogPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $skill = $payload->getSkill();
        $scope = $this->skillScope->forSession(isset($this->session) ? $this->session : null);
        $manifest = $scope === null
            ? SkillManifest::emptyFor(['ui'])
            : $this->skills->manifestFor($scope, ['ui']);
        $ref = $payload->getRef();
        $link = trim($skill) === '' && $payload->getHref() !== '';
        if ($link) {
            [$skill, $ref] = self::fromHref($manifest->skills(), $payload->getHref());
        }
        $entry = $manifest->findSkill($skill);
        $staff = !isset($this->access) || $this->access->isStaff();

        // A member is told the same of a staff app as of one that does not
        // exist: a 403 named the site's staff apps to them (Fable, app-audience).
        if (!$staff && $entry !== null && !$this->access->offers($entry)) {
            $entry = null;
        }

        if ($entry === null || !$entry->isUi()) {
            return $resource
                ->setStatusCode(422)
                ->setContent((string) json_encode([
                    'error' => $entry === null
                        ? "Unknown skill '{$skill}'."
                        : "Skill '{$skill}' is not a UI-skill (no dialog to open).",
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setHeader('Content-Type', 'application/json');
        }

        // Its window would refuse this person (an editor and Prompts), or it is
        // not for them at all (a member and a staff app): say so here rather
        // than open a window that answers 403.
        if (isset($this->access) && !$this->access->offers($entry)) {
            return $resource
                ->setStatusCode(403)
                ->setContent((string) json_encode(['error' => "{$entry->name} is not open to your account."], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setHeader('Content-Type', 'application/json');
        }

        // Optional context (e.g. open Files at a folder): appended to the entry
        // URL as ?path= and reflected in the window title.
        $entryUrl = (string) $entry->entry;
        $title = $entry->name;
        // A ref names a page of the site's graph, and the window takes its
        // title: a member guessing refs read the titles of the staff's pages,
        // drafts too. Their windows open without one. A link they followed keeps its
        // ref, since the app itself decides whether they may read it; not the title.
        $ref = $staff || $link ? trim($ref) : '';
        if ($ref !== '') {
            $entryUrl .= (str_contains($entryUrl, '?') ? '&' : '?') . 'ref=' . rawurlencode($ref);

            // The window is named after the place, not after the app: a person
            // opening five pages needs to tell those windows apart.
            $mapped = $staff ? $this->graph->nodeByRef($ref) : null;
            if ($mapped !== null && $mapped->getTitle() !== '') {
                $title = $mapped->getTitle();
            }
        }

        $path = trim($payload->getPath());
        if ($path !== '') {
            $entryUrl .= (str_contains($entryUrl, '?') ? '&' : '?') . 'path=' . rawurlencode($path);
            $base = basename($path);
            if ($base !== '') {
                $title = $base;
            }
        }

        // Closing a window closes what it opened: one still on its way would outlive it.
        // And at the limit another window, with what was typed in it, would go for a link:
        // the link is followed in its own window instead.
        $parent = $payload->getParentId();
        $open = $parent === null ? [] : array_column($this->dialogs->list(), 'id');
        $refused = match (true) {
            $parent === null => null,
            !in_array($parent, $open, true) => 'The window this was opened from is closed.',
            count($open) >= OpenDialogStore::MAX_DIALOGS => 'Too many windows are open.',
            default => null,
        };
        if ($refused !== null) {
            return $resource
                ->setStatusCode(409)
                ->setContent((string) json_encode(['error' => $refused], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setHeader('Content-Type', 'application/json');
        }

        $dialog = $this->dialogs->open(
            skill: $entry->name,
            title: $title,
            icon: $entry->icon,
            entry: $entryUrl,
            parentId: $parent,
        );

        return $resource
            ->setContent((string) json_encode(['dialog' => $dialog], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }

    /**
     * The app a link belongs to and the record it names: the UI app whose entry
     * is the link's path, and its `ref`. Only a link carrying a ref opens a
     * window this way; anything else answers no app.
     *
     * @param list<\Semitexa\Assistant\Domain\Model\SkillEntry> $skills
     * @return array{0: string, 1: string}
     */
    private static function fromHref(array $skills, string $href): array
    {
        $path = (string) parse_url($href, PHP_URL_PATH);
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $ref = is_string($query['ref'] ?? null) ? trim($query['ref']) : '';
        if ($path === '' || $ref === '') {
            return ['', ''];
        }
        foreach ($skills as $skill) {
            if ($skill->isUi() && is_string($skill->entry) && (string) parse_url($skill->entry, PHP_URL_PATH) === $path) {
                return [$skill->name, $ref];
            }
        }

        return ['', ''];
    }
}
