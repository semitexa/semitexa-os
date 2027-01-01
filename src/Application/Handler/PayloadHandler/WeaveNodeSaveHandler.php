<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\WeaveNodeSavePayload;
use Semitexa\Os\Application\Service\OsGraph;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsReplies;

/**
 * Persist Workspace node edits — rename + merge properties. When the edited node
 * is the "self" node, the display name is also mirrored to OsPreferences so the
 * whole OS (greeting, etc.) stays coherent with what the owner typed about
 * themselves.
 */
#[AsPayloadHandler(payload: WeaveNodeSavePayload::class, resource: ResourceResponse::class)]
final class WeaveNodeSaveHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    #[InjectAsReadonly]
    protected OsGraph $osGraph;

    public function handle(WeaveNodeSavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $props = [];
        if (trim($payload->getPropsJson()) !== '') {
            $decoded = json_decode($payload->getPropsJson(), true);
            foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
                $props[(string) $name] = $value;
            }
        }

        $title = trim($payload->getTitle());
        $graph = $this->osGraph->mine();
        $saved = $graph->node($payload->getId());
        if ($saved !== null && OsGraph::isTheSites($saved)) {
            return $this->json($resource, ['ok' => false, 'error' => OsReplies::say('weave.the-site-s', [], 'That is on the site\'s own map. It cannot be changed here.')], 403);
        }
        // Their own form holds the name they go by. Left as it is, it names nothing: a name taken elsewhere stays, here and there.
        if ($saved !== null && ($saved->getProperties()['is_self'] ?? false) === true && $title === $this->osGraph->nameOn($saved)) {
            $title = '';
        }
        $node = $graph->updateNode($payload->getId(), $title !== '' ? $title : null, $props);

        if ($node === null) {
            return $this->json($resource, ['ok' => false, 'error' => 'Unknown node.'], 404);
        }

        // Keep the OS's idea of the user's name in step with the self node.
        if (($node->getProperties()['is_self'] ?? false) === true && $title !== '') {
            try {
                $this->prefs->setUserName($title);
            } catch (\InvalidArgumentException) {
                // leave the name as-is if it didn't pass sanitisation
            }
        }

        return $this->json($resource, ['ok' => true, 'node' => $node->toArray()], 200);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(ResourceResponse $resource, array $body, int $status): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
