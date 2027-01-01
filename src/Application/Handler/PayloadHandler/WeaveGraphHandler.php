<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\WeaveGraphPayload;
use Semitexa\Os\Application\Service\OsGraph;
use Semitexa\Os\Application\Service\OsReplies;
use Semitexa\Weave\Domain\Model\Node;

/**
 * Serve the Weave graph for the Ambient Workspace (3D force-graph). Shapes the
 * store's nodes/edges into the renderer's {nodes, links} and guarantees a single
 * "self" node exists — the concept's "Me at the centre of everything", so a fresh
 * OS opens onto one node the owner can click to introduce themselves.
 */
#[AsPayloadHandler(payload: WeaveGraphPayload::class, resource: ResourceResponse::class)]
final class WeaveGraphHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsGraph $osGraph;

    public function handle(WeaveGraphPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $graph = $this->osGraph->mine();
        // Contextual (ego) view: centre on one node, show only its local world.
        // This is the concept's primary navigation as the graph grows — the
        // global constellation is the overview, the local view is where you work.
        $focus = trim($payload->getFocus());
        // Intent path: resolve an entity NAME into a focus server-side, so the
        // shell and the show-in-world skill share one matcher (GraphStore::search).
        if ($focus === '' && trim($payload->getFocusQuery()) !== '') {
            $hit = $graph->search(trim($payload->getFocusQuery()), 1)[0] ?? null;
            $focus = $hit?->getId() ?? '';
        }
        $focusNode = $focus !== '' ? $graph->node($focus) : null;
        $focus = $focusNode?->getId() ?? '';
        $data = $focus !== ''
            ? $graph->subgraph($focus, $payload->getDepth())
            : $graph->graph();

        $self = $this->osGraph->self($graph);
        $selfId = $self->getId();

        if ($focus === '') {
            // The owner node is guaranteed by OsGraph (created on first use); make
            // sure a freshly-created one is included in this render's node list.
            $present = false;
            foreach ($data['nodes'] as $node) {
                if ($node->getId() === $selfId) {
                    $present = true;
                    break;
                }
            }
            if (!$present) {
                $data['nodes'][] = $self;
            }
        }

        // A person without a name sees the console's word in its place. The page is told that it is no name: their form asks for one.
        $name = $this->osGraph->nameOn($self);
        $you = $name !== '' ? $name : OsReplies::resolve('os.shell.you', [], OsGraph::NAMELESS);
        $label = static fn (Node $n): string => $n->getId() === $selfId ? $you : $n->getTitle();
        $nodes = array_map(static fn (Node $n): array => [
            'id' => $n->getId(),
            'label' => $label($n),
            'kind' => $n->getKind()->value,
            'self' => $n->getId() === $selfId,
            'nameless' => $n->getId() === $selfId && $name === '',
            // On the site's own map: theirs to look at and to add to, and nobody's to change here.
            'site' => OsGraph::isTheSites($n),
            // The record a node mirrors, when it mirrors one. The shell needs it
            // to open the right editor; without it a page node knows what kind
            // of thing it is and not which thing.
            'props' => $n->getRef() === null ? $n->getProperties() : $n->getProperties() + ['ref' => $n->getRef()],
        ], $data['nodes']);

        $links = array_map(static fn ($e): array => [
            'source' => $e->getFromId(),
            'target' => $e->getToId(),
            'relation' => $e->getRelation(),
        ], $data['edges']);

        return $resource
            ->setContent((string) json_encode(
                [
                    'nodes' => $nodes,
                    'links' => $links,
                    'self' => $selfId,
                    'focus' => $focusNode !== null ? ['id' => $focusNode->getId(), 'label' => $label($focusNode)] : null,
                ],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ))
            ->setHeader('Content-Type', 'application/json');
    }
}
