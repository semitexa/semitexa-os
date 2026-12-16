<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;

/**
 * Save the signed-in person's note from the Notes app.
 */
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

    /** The Notes page that sent it (a random id per page load), '' for none. */
    private string $page = '';

    /** The save's number on that page, rising. */
    private int $seq = 0;

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        $errors = [];
        if ($this->text === null) {
            $errors['text'] = ['The note\'s text is required; send "" to clear it.'];
        }
        if ($this->page !== '' && preg_match('/^[A-Za-z0-9-]{1,64}$/', $this->page) !== 1) {
            $errors['page'] = ['A page id is 1 to 64 letters, digits or dashes.'];
        }
        if ($this->seq < 0) {
            $errors['seq'] = ['A save number is not negative.'];
        }

        return $errors;
    }

    public function getPage(): string
    {
        return $this->page;
    }

    public function setPage(string $page): void
    {
        $this->page = $page;
    }

    public function getSeq(): int
    {
        return $this->seq;
    }

    public function setSeq(int $seq): void
    {
        $this->seq = $seq;
    }

    public function getText(): string
    {
        return $this->text ?? '';
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }
}
