<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\NotesSkill;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;

/**
 * Save the signed-in person's note from the Notes app.
 */
#[PartOfApp(NotesSkill::class)]
#[AsProtectedPayload(
    path: '/os/notes',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class NotesSavePayload implements ValidatablePayloadInterface, OsContentSurfaceInterface
{
    /** Null when the request named no text: '' clears the note, a missing field must not. */
    private ?string $text = null;

    /** Whom the page was made for: {@see NotesStore::mark()}. */
    private string $account = '';

    /** The text is the one an older version left in the browser: it is kept only where there is no note. */
    private bool $adopt = false;

    /** Which page sends it, and which of its saves it is: {@see NotesStore::write()}. */
    private string $page = '';

    private int $turn = 0;

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        return $this->text === null ? ['text' => [OsWords::ofConsole()->say('os.notes.refused.no-text')]] : [];
    }

    public function getText(): string
    {
        return $this->text ?? '';
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }

    public function getAccount(): string
    {
        return $this->account;
    }

    public function setAccount(string $account): void
    {
        $this->account = $account;
    }

    public function isAdopt(): bool
    {
        return $this->adopt;
    }

    public function setAdopt(bool $adopt): void
    {
        $this->adopt = $adopt;
    }

    public function getPage(): string
    {
        return $this->page;
    }

    public function setPage(string $page): void
    {
        $this->page = $page;
    }

    public function getTurn(): int
    {
        return $this->turn;
    }

    public function setTurn(int $turn): void
    {
        $this->turn = $turn;
    }
}
