<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Os\Application\Service\OsWords;

/**
 * Keep the note the Notes app sends as the signed-in person's own, if its page was made for them.
 */
#[AsPayloadHandler(payload: NotesSavePayload::class, resource: ResourceResponse::class)]
final class NotesSaveHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected NotesStore $notes;

    public function handle(NotesSavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        if ($payload->getAccount() !== $this->notes->mark()) {
            // Somebody else signed in on this browser since: their note stays, and so does the text in the page.
            return self::json($resource, 409, ['ok' => false, 'error' => OsWords::ofConsole()->say('os.notes.refused.another-account')]);
        }
        try {
            if (!$payload->isAdopt()) {
                $this->notes->write($payload->getText(), $payload->getPage(), $payload->getTurn());
            } elseif (($note = $this->notes->adopt($payload->getText(), $payload->getPage(), $payload->getTurn())) !== null) {
                // The page shows the note there is by now.
                return self::json($resource, 409, ['ok' => false, 'text' => $note]);
            }
        } catch (\InvalidArgumentException $e) {
            return self::json($resource, 422, ['ok' => false, 'error' => $e->getMessage()]);
        }

        return self::json($resource, 200, ['ok' => true]);
    }

    /** @param array<string, bool|string> $body */
    private static function json(ResourceResponse $resource, int $status, array $body): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
