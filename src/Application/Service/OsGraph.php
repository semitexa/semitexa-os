<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Weave\Application\Service\GraphStore;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Contract\OwnedGraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Model\Edge;
use Semitexa\Weave\Domain\Model\Node;
use Semitexa\Weave\Domain\Model\Relation;

/**
 * The OS's view of the Weave — the seam between the assistant and the pure
 * {@see GraphStore} data layer. This is where OS-specific graph concepts live
 * (the "self" node = the person; recording/recalling "your world") so the weave
 * package stays free of any OS/LLM knowledge. Every account has a graph of its
 * own ({@see mine()}): what one person told the assistant is not read by another.
 * Handlers inject it; the assistant's skills ({@see WeaveRememberSkill},
 * {@see WeaveRecallSkill}) `new` it — hence the lazy fallbacks, same convention
 * as OsPreferences/SkinStore.
 */
#[AsService]
final class OsGraph
{
    private const MODULE = 'os';

    /** How many search hits a focused recall expands with their relations. */
    private const RECALL_HITS = 6;

    /** Relations shown per thing — a hub must not flood the reply. */
    private const RECALL_RELATIONS_PER_NODE = 4;

    /** Entries carried in the standing briefing — this rides on EVERY turn. */
    private const BRIEFING_ENTRIES = 12;

    /** Per-request memo for the briefing — see {@see worldBriefing()}. */
    private const BRIEFING_MEMO_KEY = 'os.graph.briefing';

    /** Settings key caching the id of a person's own node, each account's under its own — see {@see self()}. */
    private const SELF_ID_KEY = 'graph.self_node_id';

    /** Whose the graph of the time before accounts had their own has become. */
    private const CLAIMED_KEY = 'graph.claimed_by';

    /** That the old graph and one begun for the same person meanwhile have one person in the middle, for each who could take it. */
    private const ONE_SELF_KEY = 'graph.one_self';

    /** What writes personal rows here. Everything else in a site's graph mirrors its content, and is the site's. */
    private const PERSONAL = ['os:self', 'os:assistant', 'os:files', self::FROM_WORKSPACE, self::FROM_WEAVER];
    public const string FROM_WORKSPACE = 'os:workspace';
    public const string FROM_WEAVER = 'os:weaver';

    /** The title of the person's own node until they name it ({@see nameOn()}). */
    public const string NAMELESS = 'You';

    #[InjectAsReadonly]
    protected GraphStoreInterface $graph;

    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /** Only ever read to key the per-request briefing memo — see worldBriefing(). */
    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /**
     * The graph of whoever asks: what they told the assistant and what it noticed in their conversation, beside the
     * site's own map, which everybody of its staff reads and nobody changes here. With no account on the request (a
     * desktop whose sign-in is off, a machine) it is the site's graph itself, as before.
     *
     * @throws \LogicException the project's own graph store keeps no accounts apart
     */
    public function mine(): GraphStoreInterface
    {
        $graph = $this->of(ConversationStore::currentOwner());
        if ($graph instanceof OwnedGraphStoreInterface && $this->mayTakeWhatWasShared()) {
            $this->claimWhatWasShared($graph);
        }

        return $graph;
    }

    /** {@see mine()} of a named owner of a conversation ({@see ConversationStore::currentOwner()}): for the weaver, which nobody asks. */
    public function of(string $owner): GraphStoreInterface
    {
        $graph = $this->graph();
        if ($owner === ConversationStore::SITE_OWNER) {
            return $graph;
        }
        if (!$graph instanceof OwnedGraphStoreInterface) {
            throw new \LogicException('The graph store of this project keeps no accounts apart (' . OwnedGraphStoreInterface::class . '), so what one person told the assistant would be read by others.');
        }

        return $graph->withoutShared(self::PERSONAL)->forOwner($owner);
    }

    /** Whether a node that somebody signed in reads is the site's and not theirs: no form of theirs changes it. */
    public static function isTheSites(Node $node): bool
    {
        return $node->getOwnerId() === '' && OsPersonalSetting::account() !== null;
    }

    private static function ownerOf(GraphStoreInterface $graph): string
    {
        return $graph instanceof OwnedGraphStoreInterface ? $graph->ownerId() : '';
    }

    /**
     * Whether what the assistant was told before every person had a memory of their own is for whoever asks: the site's
     * owner, or an admin of it. Not on somebody's own machine, where it is the memory of the person at it, who has no
     * account. Nor, on one of several sites, for the server's owner, who may open each of them: nothing would give it back
     * to the people of that site.
     */
    private function mayTakeWhatWasShared(): bool
    {
        $principal = AuthContextStore::getUser();
        if (!$principal instanceof UserPrincipal || !$principal->user->getRole()->canManageUsers() || OsAuthPolicy::isOnesOwnMachine()) {
            return false;
        }
        $site = TenantContextAccess::tenantId($this->tenantContextStore()->tryGet());

        return $site === null || $principal->user->getTenantId() === $site;
    }

    /** It goes to whoever of them asks first. Until then nobody reads it ({@see of()}). */
    private function claimWhatWasShared(OwnedGraphStoreInterface $graph): void
    {
        $owner = $graph->ownerId();
        try {
            if ($this->settings()->get(self::MODULE, self::CLAIMED_KEY) === null) {
                $graph->claimShared(self::PERSONAL);
                $this->settings()->set(self::MODULE, self::CLAIMED_KEY, $owner);
            }
            // Apart from the claim, which is done by then: a failure here is made good the next time they ask.
            if ($this->settings()->getForUser(self::MODULE, self::ONE_SELF_KEY, $owner) === null) {
                $this->leaveOneSelf($graph);
                $this->settings()->setForUser(self::MODULE, self::ONE_SELF_KEY, '1', $owner);
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('What the assistant was told before could not be given an owner', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /** The weaver may have begun a graph of theirs before the old one came to it: one person in the middle, with everything on them. */
    private function leaveOneSelf(OwnedGraphStoreInterface $graph): void
    {
        $self = $this->self($graph);
        foreach ($graph->nodesByKind(NodeKind::Person) as $node) {
            if ($node->getId() !== $self->getId() && self::isSelf($node, $graph->ownerId())) {
                $graph->mergeNodes($self->getId(), $node->getId());
            }
        }
    }

    private static function isSelf(Node $node, string $owner): bool
    {
        return ($node->getProperties()['is_self'] ?? false) === true && $node->getOwnerId() === $owner;
    }

    /**
     * The person's own node ("Я"), the centre of their graph. Created once (a Person flagged is_self, seeded from the
     * name they go by) so that their world always has a root to hang off.
     *
     * @param ?GraphStoreInterface $graph whose ({@see of()}); null for whoever asks
     */
    public function self(?GraphStoreInterface $graph = null): Node
    {
        $graph ??= $this->mine();
        $owner = self::ownerOf($graph);
        // Fast path: the owner node's id is cached in settings, so this is a
        // single PK lookup. self() is called on nearly every assistant turn
        // (remember / recall / attach / weave-anchoring); the old
        // nodesByKind(Person) scan loaded EVERY person and filtered is_self in
        // PHP each time — unbounded and quadratic as the graph grows.
        $cachedId = $owner === ''
            ? $this->settings()->get(self::MODULE, self::SELF_ID_KEY)
            : $this->settings()->getForUser(self::MODULE, self::SELF_ID_KEY, $owner);
        if (is_string($cachedId) && $cachedId !== '') {
            $node = $graph->node($cachedId);
            if ($node !== null && self::isSelf($node, $owner)) {
                return $node;
            }
        }

        // Self-healing fallback — first-ever resolution, or the cached node
        // vanished. Scan once, cache the id so every later call is O(1).
        foreach ($graph->nodesByKind(NodeKind::Person) as $node) {
            if (self::isSelf($node, $owner)) {
                $this->cacheSelfId($owner, $node->getId());

                return $node;
            }
        }

        $name = $owner === '' ? $this->prefs()->userName() : $this->prefs()->userNameOf($owner);
        $created = $graph->upsertNode(NodeKind::Person, $name !== '' ? $name : self::NAMELESS, ['is_self' => true], 'os:self');
        $this->cacheSelfId($owner, $created->getId());

        return $created;
    }

    /**
     * What the person is called on their own node: the name they gave it, else the one they go by in the console, and '' while
     * they gave none. Who names it "You" goes by that in the console too, until they take another name there.
     */
    public function nameOn(Node $self): string
    {
        return $self->getTitle() === self::NAMELESS ? $this->prefs()->userName() : $self->getTitle();
    }

    private function cacheSelfId(string $owner, string $id): void
    {
        try {
            $owner === ''
                ? $this->settings()->set(self::MODULE, self::SELF_ID_KEY, $id)
                : $this->settings()->setForUser(self::MODULE, self::SELF_ID_KEY, $id, $owner);
        } catch (\Throwable) {
            // Best-effort cache — a settings write failure only costs the next
            // call another scan, never correctness.
        }
    }

    /**
     * Record something in the user's world as a connected node — linked to a
     * named existing thing if given, otherwise to the owner.
     *
     * @return array{node: Node, parent: Node}
     */
    public function remember(string $title, string $kind = '', string $connectTo = ''): array
    {
        $title = trim($title);
        if ($title === '') {
            throw new \InvalidArgumentException('Nothing to record.');
        }
        $nodeKind = $kind !== '' ? (NodeKind::tryFromLoose($kind) ?? NodeKind::Topic) : NodeKind::Topic;
        $node = $this->mine()->upsertNode($nodeKind, $title, [], 'os:assistant');

        $self = $this->self();
        $parent = $self;
        $connectTo = trim($connectTo);
        if ($connectTo !== '') {
            $found = $this->mine()->search($connectTo, 1);
            if (isset($found[0]) && $found[0]->getId() !== $node->getId()) {
                $parent = $found[0];
            }
        }
        if ($parent->getId() !== $node->getId()) {
            // The new thing is the subject, and grounding to the owner is not
            // containment: "Anna part_of you" was both backwards and untrue.
            $parent->getId() === $self->getId()
                ? $this->mine()->addEdge($node->getId(), $parent->getId(), Relation::RELATED_TO, 100, 'os:assistant')
                : $this->mine()->addEdge($node->getId(), $parent->getId(), Relation::PART_OF, 100, 'os:assistant');
        }

        return ['node' => $node, 'parent' => $parent];
    }

    /**
     * Files-as-nodes: attach a real filesystem path to the user's world as a
     * folder/file LEAF node. Linked to the best-matching existing entity — the
     * path's basename (then its stem: "semitexa.dev" → "semitexa") is searched
     * in the graph, preferring non-file entities so a folder lands under its
     * project, not under another folder — else grounded to the owner. Clicking
     * the node in the Workspace opens the Files app right there, so this is the
     * closing of the loop: browse → attach → see in the world → open back.
     * Idempotent: re-attaching the same path refreshes the node's `path`.
     *
     * @return array{node: Node, parent: Node}
     */
    public function attachPath(string $path, string $kind = 'folder', string $connectTo = ''): array
    {
        $path = rtrim(trim($path), '/');
        if ($path === '' || $path[0] !== '/') {
            throw new \InvalidArgumentException('An absolute path is required.');
        }
        $title = basename($path);
        if ($title === '') {
            throw new \InvalidArgumentException('The filesystem root cannot be attached.');
        }

        $nodeKind = $kind === 'file' ? NodeKind::File : NodeKind::Folder;
        $node = $this->mine()->upsertNode($nodeKind, $title, ['path' => $path], 'os:files');

        $parent = $this->resolveAttachParent($node, $title, trim($connectTo));
        if ($parent->getId() !== $node->getId()) {
            // The folder is part of the project, not the project of the folder.
            $parent->getId() === $this->self()->getId()
                ? $this->mine()->addEdge($node->getId(), $parent->getId(), Relation::RELATED_TO, 100, 'os:files')
                : $this->mine()->addEdge($node->getId(), $parent->getId(), Relation::PART_OF, 100, 'os:files');
        }

        return ['node' => $node, 'parent' => $parent];
    }

    /** The entity a path should hang off (see attachPath) — never a file/folder unless named explicitly. */
    private function resolveAttachParent(Node $node, string $title, string $connectTo): Node
    {
        $leafKinds = [NodeKind::File, NodeKind::Folder];

        if ($connectTo !== '') {
            $found = $this->mine()->search($connectTo, 1);
            if (isset($found[0]) && $found[0]->getId() !== $node->getId()) {
                return $found[0];
            }
        }

        $stem = (string) preg_split('/[.\-_ ]+/', $title, 2)[0];
        foreach (array_unique([$title, mb_strlen($stem) >= 3 ? $stem : '']) as $term) {
            if ($term === '') {
                continue;
            }
            foreach ($this->mine()->search($term, 5) as $hit) {
                if ($hit->getId() !== $node->getId() && !in_array($hit->getKind(), $leafKinds, true)) {
                    return $hit;
                }
            }
        }

        return $this->self();
    }

    /**
     * The project-first view the Files app boots from: every Project node with
     * its resolved root folder and a per-kind census of what hangs off it.
     * Projects are the gravitational centre of the Weave (see NodeKind), so
     * this IS the OS's project list — no filesystem scanning involved.
     *
     * Root resolution: the project's own `path` property (an explicit root)
     * wins; else the first attached Folder neighbour that carries a path
     * (attachPath hangs folders off projects with one PART_OF hop); else null
     * — the project exists in the world but has no files yet.
     *
     * @return list<array{id: string, title: string, path: string|null, folders: list<array{title: string, path: string}>, counts: array<string, int>, updated_at: string|null}>
     */
    public function projects(): array
    {
        $projects = [];
        foreach ($this->mine()->nodesByKind(NodeKind::Project) as $project) {
            $folders = [];
            $counts = [];
            foreach ($this->mine()->neighborhood($project->getId())['neighbors'] as $neighbor) {
                if (($neighbor->getProperties()['is_self'] ?? false) === true) {
                    continue; // the owner is the graph's root, not project content
                }
                $counts[$neighbor->getKind()->value] = ($counts[$neighbor->getKind()->value] ?? 0) + 1;
                $path = $neighbor->getProperties()['path'] ?? null;
                if ($neighbor->getKind() === NodeKind::Folder && is_string($path) && $path !== '') {
                    $folders[] = ['title' => $neighbor->getTitle(), 'path' => $path];
                }
            }

            $ownPath = $project->getProperties()['path'] ?? null;
            $projects[] = [
                'id' => $project->getId(),
                'title' => $project->getTitle(),
                'path' => is_string($ownPath) && $ownPath !== '' ? $ownPath : ($folders[0]['path'] ?? null),
                'folders' => $folders,
                'counts' => $counts,
                'updated_at' => $project->getUpdatedAt()?->format('c'),
            ];
        }

        return $projects;
    }

    /**
     * Recall from the graph: matches for a query term, or (no term) a summary of
     * what is connected to the owner. Returns assistant-ready prose.
     */
    public function recall(string $query = ''): string
    {
        $query = trim($query);
        $selfId = $this->self()->getId();
        $words = OsWords::ofConsole();

        if ($query !== '') {
            $hits = $this->mine()->search($query, self::RECALL_HITS);
            if ($hits === []) {
                return $words->say('os.replies.weave.recall.unknown', ['query' => $query]);
            }

            $lines = [];
            foreach ($hits as $hit) {
                $view = $this->mine()->neighborhood($hit->getId());
                $lines[] = $this->recallLine($hit, $view['neighbors'], $view['edges'], $selfId, words: $words);
            }

            return $words->say('os.replies.weave.recall.about', ['query' => $query]) . "\n" . implode("\n", $lines);
        }

        $view = $this->mine()->neighborhood($selfId);
        $neighbors = $view['neighbors'];
        if ($neighbors === []) {
            return $words->say('os.replies.weave.recall.empty');
        }

        $lines = [];
        foreach ($neighbors as $neighbor) {
            $lines[] = $this->recallLine($neighbor, [$this->selfNodeFrom($view)], $view['edges'], $selfId, $neighbor->getId(), $words);
        }

        return $words->say('os.replies.weave.recall.now') . "\n" . implode("\n", $lines);
    }

    /**
     * The standing briefing about the user, for the assistant's system prompt.
     *
     * recall() answers a question; this answers none — it is what the assistant
     * carries into every turn so it can use what it knows without being asked.
     * The skill alone was never enough: the model had to decide to call it, and
     * nothing in the persona told it the graph existed.
     *
     * Best-effort by construction. An empty graph, a missing table or a DB
     * hiccup must cost the assistant its memory for that turn, never its
     * persona — the caller renders nothing when this returns ''.
     */
    public function worldBriefing(int $limit = self::BRIEFING_ENTRIES): string
    {
        // Memoized per request, not per call. The persona is rebuilt inside the
        // skill loop's step budget — up to five steps on a tool-calling backend
        // — so an unmemoized briefing would repeat its ~5 queries on every step
        // of every turn. CoroutineLocal rather than a property, because a
        // container-managed service is shared across concurrent coroutines.
        //
        // KEYED BY TENANT, even though a request coroutine only ever serves one.
        // TenantFanoutInterface::eachTenant() walks every tenant inside a SINGLE
        // coroutine — that is how the weave timer works — so a bare key would
        // hand one tenant's private briefing to the next the moment anything
        // builds a persona under a fan-out. Same reasoning as the override
        // store's per-tenant memo.
        $tenant = TenantContextAccess::tenantIdOrDefault($this->tenantContextStore()->tryGet());

        // Keyed by the LIMIT as well: a briefing built for worldBriefing(1) is
        // not the answer to a later default-sized call in the same coroutine,
        // and a default-sized one is not the answer to a smaller ask.
        // And by whose it is: the same coroutine may speak for two people.
        $key = $tenant . "\0" . ConversationStore::currentOwner() . "\0" . $limit;

        /** @var array<string, string> $memo */
        $memo = CoroutineLocal::get(self::BRIEFING_MEMO_KEY, []);
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $memo[$key] = $this->buildBriefing($limit);
        CoroutineLocal::set(self::BRIEFING_MEMO_KEY, $memo);

        return $memo[$key];
    }

    /**
     * The ambient tenant store, injected or built.
     *
     * The store keeps the context in a coroutine-local, so an instance built
     * here reads exactly what an injected one would. That matters because the
     * persona constructs OsGraph bare — personas are not container-built — so
     * the old `isset() ? tryGet() : null` answered 'default' for every briefing
     * ever rendered, and under a tenant fan-out would have keyed one tenant's
     * standing memory under the next tenant's turn.
     */
    private function tenantContextStore(): TenantContextStoreInterface
    {
        return $this->tenantContextStore ??= new DefaultTenantContextStore();
    }

    private function buildBriefing(int $limit): string
    {
        try {
            $selfId = $this->self()->getId();
            $view = $this->mine()->neighborhood($selfId);
            $neighbors = $view['neighbors'];
            if ($neighbors === []) {
                return '';
            }

            $self = $this->selfNodeFrom($view);
            $lines = [];
            foreach (array_slice($neighbors, 0, $limit) as $neighbor) {
                $lines[] = $this->recallLine($neighbor, [$self], $view['edges'], $selfId, $neighbor->getId());
            }

            return implode("\n", $lines);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * One recall line: the thing, and — the part that used to be thrown away —
     * how it actually relates to the rest of the world.
     *
     * A bare list of titles tells the assistant that "Дмитро" and "гітара" exist
     * and nothing else, so it cannot answer that Дмитро teaches the user or that
     * the guitar is an interest. The edges are already in hand from
     * neighborhood(); this renders them.
     *
     * Relations are printed as the stored triple rather than turned into a
     * sentence. The weaver emits both directions for the same pair (measured:
     * "гітара interested_in <user>" alongside "<user> works_on Semitexa"), so any
     * phrasing that assumed a direction would confidently state the reverse of
     * what is recorded. The triple is honest about what the graph holds.
     *
     * @param list<Node> $others  nodes that may sit at the other end of an edge
     * @param list<Edge> $edges   every edge in the view, filtered here
     * @param string     $focusId the node whose edges to render (defaults to $node)
     */
    private function recallLine(Node $node, array $others, array $edges, string $selfId, string $focusId = '', ?OsWords $words = null): string
    {
        $focusId = $focusId !== '' ? $focusId : $node->getId();
        $titles = [$node->getId() => $node->getTitle()];
        foreach ($others as $other) {
            $titles[$other->getId()] = $other->getTitle();
        }
        $you = $words?->say('os.shell.you', [], self::NAMELESS) ?? self::NAMELESS;
        $titles[$selfId] = mb_strtolower($you);

        $rendered = [];
        foreach ($edges as $edge) {
            if ($edge->getFromId() !== $focusId && $edge->getToId() !== $focusId) {
                continue;
            }
            $from = $titles[$edge->getFromId()] ?? null;
            $to = $titles[$edge->getToId()] ?? null;
            if ($from === null || $to === null) {
                continue;
            }
            $rendered[] = $from . ' ' . $edge->getRelation() . ' ' . $to;
            if (count($rendered) >= self::RECALL_RELATIONS_PER_NODE) {
                break;
            }
        }

        $kind = $node->getKind()->value;
        $title = $node->getId() === $selfId ? $this->nameOn($node) : $node->getTitle();
        $line = '• ' . ($title !== '' ? $title : $you) . ' (' . ($words?->say('os.shell.kind_' . $kind, [], $kind) ?? $kind) . ')';

        return $rendered === [] ? $line : $line . ' — ' . implode(', ', array_unique($rendered));
    }

    /**
     * The owner node as it appears inside its own neighbourhood view.
     *
     * @param array{node: Node|null, edges: list<Edge>, neighbors: list<Node>} $view
     */
    private function selfNodeFrom(array $view): Node
    {
        $node = $view['node'];

        return $node instanceof Node ? $node : $this->self();
    }

    private function graph(): GraphStoreInterface
    {
        return $this->graph ??= new GraphStore();
    }

    private function prefs(): OsPreferences
    {
        return $this->prefs ??= new OsPreferences();
    }

    private function settings(): SettingsStoreInterface
    {
        return $this->settings ??= new SettingsStore();
    }
}
