<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Service\NotesStore;

/**
 * Keep the note the Notes app sends as the signed-in person's own.
 */
#[AsPayloadHandler(payload: NotesSavePayload::class, resource: ResourceResponse::class)]
final class NotesSaveHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected NotesStore $notes;

    public function handle(NotesSavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        try {
            // A dropped save is not an error: a newer one from the same page is kept.
            $kept = $this->notes->write($payload->getText(), $payload->getPage(), $payload->getSeq());
            $body = ['ok' => true, 'stale' => !$kept];
        } catch (\InvalidArgumentException $e) {
            $resource->setStatusCode(422);
            $body = ['ok' => false, 'error' => $e->getMessage()];
        }

        return $resource
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
