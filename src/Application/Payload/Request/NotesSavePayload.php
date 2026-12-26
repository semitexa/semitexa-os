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

    /** The page has the text an older version left in the browser: {@see NotesStore::adopt()}. */
    private bool $adopt = false;

    /** Which page sends it, and which of its saves it is: {@see NotesStore::write()}. */
    private string $page = '';

    private int $turn = 0;

    /** The last of its saves that the page has the answer to: {@see NotesStore::write()}. */
    private int $heard = 0;

    /** Which note the page changed: {@see NotesStore::write()}. */
    private ?string $over = null;

    /**
     * The lines of the text that it wrote there, in pairs: the first of a run, and the one after its last.
     * Null when it did not say: all of them.
     *
     * @var list<int>|null
     */
    private ?array $lines = null;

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

    public function getOver(): ?string
    {
        return $this->over;
    }

    public function setOver(string $over): void
    {
        $this->over = $over;
    }

    public function getHeard(): int
    {
        return $this->heard;
    }

    public function setHeard(int $heard): void
    {
        $this->heard = $heard;
    }

    /** @param array<array-key, mixed> $lines */
    public function setLines(array $lines): void
    {
        $this->lines = array_values(array_filter($lines, is_int(...)));
    }

    /** What the page wrote in the note it changed, without the lines that were there. */
    public function getTyped(): string
    {
        $text = explode("\n", $this->getText());
        $typed = [];
        $at = 0;
        foreach (array_chunk($this->lines ?? [0, count($text)], 2) as $run) {
            // Forward only: no line is taken twice, whatever a request says.
            $from = max($at, $run[0]);
            $at = max($from, $run[1] ?? count($text));
            array_push($typed, ...array_slice($text, $from, $at - $from));
        }

        return trim(implode("\n", $typed), "\n");
    }
}
