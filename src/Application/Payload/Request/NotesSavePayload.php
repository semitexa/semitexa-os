<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\NotesSkill;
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
}
