<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\DialogsListPayload;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsConsoleAccess;

/**
 * Serves the open-dialog list (Focus running set) as JSON.
 *
 * A window whose app this person may no longer open is left out, and the shell
 * closes it. It is kept, so it is back when the app is.
 */
#[AsPayloadHandler(payload: DialogsListPayload::class, resource: ResourceResponse::class)]
final class DialogsListHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OpenDialogStore $dialogs;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    public function handle(DialogsListPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $open = array_values(array_filter(
            $this->dialogs->list(),
            fn (array $dialog): bool => !isset($this->access) || $dialog['entry'] === null || $this->access->opensEntry($dialog['entry']),
        ));

        return $resource
            ->setContent((string) json_encode(['dialogs' => $open], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
