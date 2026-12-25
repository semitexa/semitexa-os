<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * Open a UI-skill as a dialog window in Focus. The skill is re-validated as a
 * UI-skill against the live manifest by the handler.
 */
#[AsProtectedPayload(
    path: '/os/dialog/open',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class OpenDialogPayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    private string $skill = '';
    private ?string $parentId = null;
    private string $path = '';

    private string $ref = '';

    private string $href = '';

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        $errors = [];
        if (trim($this->skill) === '' && $this->href === '') {
            $errors['skill'] = ['A UI-skill name, or the href of a record in one, is required.'];
        }
        if ($this->href !== '' && !str_starts_with($this->href, '/')) {
            $errors['href'] = ['The href is a path of this site.'];
        }

        return $errors;
    }

    public function getSkill(): string
    {
        return $this->skill;
    }

    public function setSkill(string $skill): void
    {
        $this->skill = $skill;
    }

    public function getParentId(): ?string
    {
        return $this->parentId;
    }

    public function setParentId(?string $parentId): void
    {
        $this->parentId = $parentId !== '' ? $parentId : null;
    }

    /**
     * Optional record the dialog should open at, appended as `?ref=` — the map's
     * name for it, e.g. 'regmus:page:3'.
     *
     * Separate from `path` on purpose: a filesystem location and a record
     * identity are different things, and overloading one for the other is how
     * a Files dialog ends up trying to list a database row.
     */
    public function getRef(): string
    {
        return $this->ref;
    }

    public function setRef(string $ref): void
    {
        $this->ref = trim($ref);
    }

    /**
     * A link inside a window to a record of an app (`/os/app/users?ref=7`), or to
     * a window the app names (`?window=quick`, #[AppWindow]): the app is the one
     * whose entry is this path. Used when no skill is named; a link no app claims
     * is refused, and the window that asked follows it itself.
     */
    public function getHref(): string
    {
        return $this->href;
    }

    public function setHref(string $href): void
    {
        $this->href = trim($href);
    }

    /** Optional context appended to the skill's entry as `?path=` (e.g. open Files at a folder). */
    public function getPath(): string
    {
        return $this->path;
    }

    public function setPath(string $path): void
    {
        $this->path = $path;
    }
}
