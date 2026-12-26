<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Attribute\AsksLlmRoute;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Os\Application\Prompt\KnowledgeGraphExtractionPrompt;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Prompt\Application\Service\PromptRenderer;
use Semitexa\Prompt\Domain\Contract\PromptRepositoryInterface;
use Semitexa\Prompt\Domain\Model\PromptMessage;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Weave\Application\Service\GraphStore;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Model\Node;
use Semitexa\Weave\Domain\Model\Relation;

/**
 * The weaver — turns conversation into graph. This is the piece that makes the
 * Weave *automatic*: the user never files anything; the weaver reads what was
 * said and quietly connects the entities it finds (people, projects, places,
 * topics…) into the knowledge graph the Workspace view renders.
 *
 * Design: BATCHED, never inline. A reply to the user must never wait for
 * extraction, and the single-slot CPU LLM must never be contended mid-exchange.
 * So the weaver consumes the durable transcript ({@see ConversationStore}) in
 * ordered batches behind a UUIDv7 cursor (settings store, module 'os'), invoked
 * by a background timer ({@see Server\WeaveTimerListener}) or `os:weave`. An
 * idle gate (newest unwoven turn must be a little old) means we weave settled
 * conversation, not the exchange currently in flight.
 *
 * Cursor semantics: advanced when a batch completes an LLM pass — including a
 * pass whose output failed to parse (retrying a poison batch forever would
 * wedge the weaver; the transcript keeps the turns, a future re-weave can
 * revisit). NOT advanced when the provider is unreachable, so nothing is lost
 * to an LLM outage; nor by what a reserve said when it cannot be read: that
 * batch waits for the model that is asked first. Graph writes are idempotent (GraphStore dedups nodes by
 * (kind, title) and edges by (from, to, relation)), so re-weaving is safe.
 */
#[AsService]
#[AsksLlmRoute('workspace', title: 'Adding what was said to the workspace')]
final class Weaver
{
    private const MODULE = 'os';
    private const CURSOR_KEY = 'weave.cursor';

    /** Max transcript turns consumed per pass — keeps the prompt small on a slow CPU model. */
    private const MAX_TURNS = 12;

    /** Max entities accepted from one pass — a runaway extraction can't flood the graph. */
    private const MAX_ENTITIES = 10;

    /** The newest unwoven turn must be at least this old — weave settled talk, not a live exchange. */
    private const IDLE_SECONDS = 75;

    /** Everything the weaver writes into the GRAPH carries this source tag. */
    private const SOURCE = 'os:weaver';

    /** Transcript-meta source tag on narration turns — the batch guard keys on it. */
    private const SOURCE_META = 'weaver';

    /**
     * Canonical env-aware selector (honours `LLM_BACKEND`) — same reasoning as
     * {@see SkillLoopRunner::$providers}.
     */
    #[InjectAsReadonly]
    protected LlmProviderResolver $providers;

    #[InjectAsReadonly]
    protected ConversationStore $conversation;

    #[InjectAsReadonly]
    protected GraphStoreInterface $graph;

    #[InjectAsReadonly]
    protected OsGraph $osGraph;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /**
     * A pass in flight. Timer::tick fires every 60s REGARDLESS of whether the
     * previous callback finished — and a weave pass can easily outlast the
     * interval (its LLM call queues behind whatever holds the single-slot CPU
     * model, e.g. a cold planner prefill). Overlapping passes all read the
     * cursor BEFORE any of them advances it, then weave the same batch and
     * narrate it repeatedly (observed live: identical narrations 6s apart).
     * The guard collapses the pile-up to one pass; skipped ticks retry later.
     */
    private bool $weaving = false;

    /**
     * The first turn of each batch that a reserve gave no graph for: only the model that is asked first gets it again.
     * Told by its turn, not by the cursor: one weaver goes through every site of the server, each with its own cursor.
     *
     * @var array<string, true>
     */
    private array $leftByReserve = [];

    private ?PromptRenderer $renderer = null;

    /**
     * The bound prompt repository — the DB-override layer in a full app. Weaver
     * OPTS IN to per-tenant prompt overrides by resolving its extraction prompt
     * through this instead of straight from the code catalog.
     */
    #[InjectAsReadonly]
    protected PromptRepositoryInterface $prompts;

    /**
     * One weave pass. Cheap when idle: no unwoven turns (or not yet settled)
     * means no LLM call at all. Never throws — this runs on a timer.
     *
     * @return array{status: string, turns: int, nodes: int, edges: int, detail: list<string>}
     */
    public function tick(): array
    {
        try {
            return $this->weave();
        } catch (\Throwable $e) {
            return ['status' => 'error: ' . $e->getMessage(), 'turns' => 0, 'nodes' => 0, 'edges' => 0, 'detail' => []];
        }
    }

    /** @return array{status: string, turns: int, nodes: int, edges: int, detail: list<string>} */
    public function weave(bool $ignoreIdleGate = false): array
    {
        $none = static fn (string $status): array => ['status' => $status, 'turns' => 0, 'nodes' => 0, 'edges' => 0, 'detail' => []];

        if ($this->weaving) {
            return $none('busy'); // a pass is already in flight — see the guard's docblock
        }
        $this->weaving = true;

        try {
            return $this->weavePass($ignoreIdleGate, $none);
        } finally {
            $this->weaving = false;
        }
    }

    /**
     * @param \Closure(string): array{status: string, turns: int, nodes: int, edges: int, detail: list<string>} $none
     * @return array{status: string, turns: int, nodes: int, edges: int, detail: list<string>}
     */
    private function weavePass(bool $ignoreIdleGate, \Closure $none): array
    {
        $cursor = $this->cursor();
        // Each person's conversation is their own (tk-os-console-private-per-user):
        // one pass weaves one person's turns, so what it noticed is told to them.
        $turns = $this->conversationStore()->nextTurnsOfOneOwner($cursor, self::MAX_TURNS);
        if ($turns === []) {
            return $none('idle');
        }
        $owner = $turns[0]['owner'];

        // Feedback-loop guard: the weaver's own narration lands in the same
        // transcript it consumes. Weave everything else, but when a batch is
        // narration-only just advance past it — no LLM pass over our own words.
        $substantive = array_values(array_filter(
            $turns,
            static fn (array $t): bool => ($t['meta']['source'] ?? '') !== self::SOURCE_META,
        ));
        if ($substantive === []) {
            $this->setCursor($turns[array_key_last($turns)]['id']);

            return $none('idle');
        }

        if (!$ignoreIdleGate && count($turns) < self::MAX_TURNS && $this->isConversationLive($turns)) {
            return $none('settling'); // mid-exchange — let it finish, weave next pass
        }

        $provider = $this->provider();
        $batch = $turns[0]['id'];
        if (isset($this->leftByReserve[$batch])) {
            $provider = ModelAtHand::first($provider);
        }
        if (!$provider->healthCheck()) {
            return $none('llm-unreachable'); // cursor untouched, unclaimed — the batch retries later
        }

        // Cross-worker single-runner: every worker's 60s timer sees the same
        // batch and, without this, all of them run the LLM extraction and
        // narrate the same result (observed live: identical narrations 6s
        // apart — the per-worker $weaving bool can't serialise across
        // processes). Atomically claim the cursor advance BEFORE the LLM call,
        // so exactly one worker proceeds and the rest bail. Claimed only after
        // the health check passed, so the common outage still leaves the
        // cursor untouched (retry preserved); a claim followed by an LLM
        // failure rolls the cursor back below.
        $batchEnd = $turns[array_key_last($turns)]['id'];
        if (!$this->settings()->claim(self::MODULE, self::CURSOR_KEY, $cursor, $batchEnd)) {
            return $none('busy'); // another worker claimed this batch
        }

        $response = $provider->complete($this->extractionRequest($substantive));
        if (!$response->success) {
            $this->setCursor($cursor); // roll back so the batch retries later
            return $none('llm-failed: ' . (string) $response->error);
        }
        // The claim already advanced the cursor past this batch (kept advanced
        // whatever the parse outcome — see class docblock).

        $parsed = $this->parse($response->content);
        if ($parsed === null && !ModelAtHand::firstAnswered($provider, $response)) {
            $this->leftByReserve[$batch] = true;
            $this->setCursor($cursor);

            return $none('llm-reserve-unparseable');
        }
        unset($this->leftByReserve[$batch]);
        if ($parsed === null) {
            return $none('unparseable');
        }

        [$nodes, $edges, $detail] = $this->apply($parsed);
        $this->narrate($owner, $detail);

        return ['status' => 'woven', 'turns' => count($substantive), 'nodes' => $nodes, 'edges' => $edges, 'detail' => $detail];
    }

    /**
     * Make the weaving visible: when a pass actually connected something, the
     * assistant says so first — a proactive turn the shell's /os/proactive poll
     * surfaces (same channel task auto-completion uses) — instead of growing the
     * graph silently. Only relation-bearing passes speak; orphan grounding alone
     * stays quiet (low signal). Best-effort: narration must never fail a pass.
     *
     * @param list<string> $detail
     */
    private function narrate(string $owner, array $detail): void
    {
        if ($detail === []) {
            return;
        }

        try {
            $shown = array_slice($detail, 0, 3);
            $more = count($detail) - count($shown);
            $this->conversationStore()->appendFor(
                $owner,
                ConversationStore::ROLE_ASSISTANT,
                'I noticed and wove into your world: ' . implode('; ', $shown)
                    . ($more > 0 ? '; and ' . $more . ' more' : '')
                    . '. Open Workspace to see the connections.',
                ['proactive' => true, 'source' => self::SOURCE_META, 'kind' => 'woven', 'skill' => 'weaver'],
            );
        } catch (\Throwable) {
            // narration is a nicety — the weave itself already succeeded
        }
    }

    /** @param list<array{id: string, at: string, role: string, text: string, meta: array<string, mixed>}> $turns */
    private function isConversationLive(array $turns): bool
    {
        $newestAt = strtotime($turns[array_key_last($turns)]['at']) ?: 0;

        return (time() - $newestAt) < self::IDLE_SECONDS;
    }

    /** @param list<array{id: string, at: string, role: string, text: string, meta: array<string, mixed>}> $turns */
    private function extractionRequest(array $turns): LlmRequest
    {
        $lines = [];
        foreach ($turns as $turn) {
            $lines[] = $turn['role'] . ': ' . mb_substr($turn['text'], 0, 400);
        }

        // projects: gravitational centres so new work-items land under them, not
        // under "self". known: existing titles, so the model reuses a canonical
        // title instead of minting a near-duplicate node. Both are raw lists — the
        // template's {% if %}/{{ …|join }} builds the hint lines.
        $prompt = (new KnowledgeGraphExtractionPrompt())->withData(
            kinds: implode('|', array_map(static fn (NodeKind $k): string => $k->value, NodeKind::personalKinds())),
            projects: array_map(
                static fn ($n): string => $n->getTitle(),
                $this->graphStore()->nodesByKind(NodeKind::Project, 12),
            ),
            // Titles carry their KIND. Without it the model reused a title but
            // refiled it — the upsert keys on (kind, title), so "Мурчик" the
            // person and "Мурчик" the topic became two nodes, and both were then
            // read back to the assistant as separate things. weave:dedup cannot
            // help: it refuses cross-kind merges, and rightly so, since person
            // "Anna" and project "Anna" are genuinely different.
            known: array_map(
                static fn ($n): string => $n->getTitle() . ' (' . $n->getKind()->value . ')',
                $this->graphStore()->graph(30, NodeKind::personalKinds())['nodes'],
            ),
        );

        // Pass the bound repository so a tenant's DB override wins (catalog
        // fallback otherwise) and the few-shot messages travel with the template.
        $rendered = $this->renderer()->render($prompt, [], $this->prompts);

        return new LlmRequest(
            systemPrompt: $rendered->system,
            userMessage: "Transcript:\n" . implode("\n", $lines),
            // The extraction examples now travel as role-tagged few-shot messages
            // (see KnowledgeGraphExtractionPrompt) instead of an inline block.
            history: array_map(
                static fn (PromptMessage $m): array => $m->toArray(),
                $rendered->messages,
            ),
        );
    }

    private function renderer(): PromptRenderer
    {
        return $this->renderer ??= new PromptRenderer();
    }

    /**
     * Parse the model's reply into the extraction shape, tolerating code fences
     * and stray prose around the JSON object.
     *
     * @return array{entities: list<array{title: string, kind: string}>, relations: list<array{from: string, to: string, relation: string}>}|null
     */
    private function parse(string $reply): ?array
    {
        $start = strpos($reply, '{');
        $end = strrpos($reply, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($reply, $start, $end - $start + 1), true);
        if (!is_array($decoded)) {
            return null;
        }

        $entities = [];
        foreach (is_array($decoded['entities'] ?? null) ? $decoded['entities'] : [] as $e) {
            $title = trim((string) ($e['title'] ?? ''));
            // A sentence is not a node title — dropping beats truncating (a cut-off
            // phrase would still be a bad node AND dedup-poison future upserts).
            $isSentence = count(preg_split('/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 8;
            if ($title === '' || mb_strlen($title) > 80 || $isSentence || strtolower($title) === 'self') {
                continue;
            }
            $entities[] = ['title' => $title, 'kind' => trim((string) ($e['kind'] ?? ''))];
            if (count($entities) >= self::MAX_ENTITIES) {
                break;
            }
        }

        $relations = [];
        foreach (is_array($decoded['relations'] ?? null) ? $decoded['relations'] : [] as $r) {
            $from = trim((string) ($r['from'] ?? ''));
            $to = trim((string) ($r['to'] ?? ''));
            $relation = trim((string) ($r['relation'] ?? ''));
            if ($from === '' || $to === '' || $relation === '' || $from === $to) {
                continue;
            }
            $relations[] = ['from' => $from, 'to' => $to, 'relation' => $relation];
        }

        return ['entities' => $entities, 'relations' => $relations];
    }

    /**
     * Write the extraction into the graph: upsert every entity, resolve relation
     * endpoints (batch titles first, then graph search, "self" = the owner), and
     * connect any orphan entity to the owner so the world stays one constellation.
     *
     * @param array{entities: list<array{title: string, kind: string}>, relations: list<array{from: string, to: string, relation: string}>} $parsed
     * @return array{0: int, 1: int, 2: list<string>}
     */
    private function apply(array $parsed): array
    {
        /** @var array<string, Node> $byTitle */
        $byTitle = [];
        $detail = [];

        foreach ($parsed['entities'] as $entity) {
            $kind = NodeKind::tryFromLoose($entity['kind']) ?? NodeKind::Topic;
            $node = $this->graphStore()->upsertNode($kind, $entity['title'], [], self::SOURCE);
            $byTitle[$this->key($entity['title'])] = $node;
        }

        $linked = [];
        $edges = 0;
        foreach ($parsed['relations'] as $relation) {
            $from = $this->resolve($relation['from'], $byTitle);
            $to = $this->resolve($relation['to'], $byTitle);
            if ($from === null || $to === null || $from->getId() === $to->getId()) {
                continue;
            }
            $this->graphStore()->addEdge($from->getId(), $to->getId(), Relation::normalise($relation['relation']), 100, self::SOURCE);
            $edges++;
            $linked[$from->getId()] = true;
            $linked[$to->getId()] = true;
            $detail[] = $from->getTitle() . ' —' . Relation::normalise($relation['relation']) . '→ ' . $to->getTitle();
        }

        // Orphans hang off the owner, mirroring WeaveRememberSkill's grounding.
        //
        // RELATED_TO, not PART_OF. An entity the model named but did not relate
        // is only known to be *in* the person's world; claiming containment
        // produced lines like "you part_of Олена" and "you part_of гітара" —
        // measured, 13 of them, and the single largest source of noise in what
        // the assistant reads back. RELATED_TO is documented as the weakest,
        // inferred edge, which is exactly what this is.
        //
        // The thing is the subject: "гітара related_to you" reads the way every
        // other neighbour line does, and PART_OF's own contract puts the child
        // first — the old order had the owner as the part.
        $self = $this->osGraph()->self();
        foreach ($byTitle as $node) {
            if (!isset($linked[$node->getId()]) && $node->getId() !== $self->getId()) {
                $this->graphStore()->addEdge($node->getId(), $self->getId(), Relation::RELATED_TO, 100, self::SOURCE);
                $edges++;
            }
        }

        return [count($byTitle), $edges, $detail];
    }

    /** "self" (or the owner's actual name) → the owner node; batch title → its node; else best graph match. */
    private function resolve(string $title, array $byTitle): ?Node
    {
        if (strtolower($title) === 'self' || $this->key($title) === $this->key($this->osGraph()->self()->getTitle())) {
            return $this->osGraph()->self();
        }
        if (isset($byTitle[$this->key($title)])) {
            return $byTitle[$this->key($title)];
        }
        $found = $this->graphStore()->search($title, 1);

        return $found[0] ?? null;
    }

    private function key(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    /**
     * Extraction wants determinism and brevity: reasoning trace off, output
     * capped — same tuning rationale as the planner's provider.
     */
    private function provider(): LlmProviderInterface
    {
        $provider = $this->providers()->route('workspace');

        return ModelAtHand::first($provider) instanceof RemoteOllamaProvider ? ModelAtHand::limited($provider, 160, 0, 500) : $provider;
    }

    public function cursor(): string
    {
        $value = $this->settings()->get(self::MODULE, self::CURSOR_KEY);

        return is_string($value) ? $value : '';
    }

    private function setCursor(string $id): void
    {
        $this->settings()->set(self::MODULE, self::CURSOR_KEY, $id);
    }

    /** Start over from the beginning of the transcript (writes stay idempotent). */
    public function resetCursor(): void
    {
        $this->setCursor('');
    }

    // Lazy fallbacks for the storage legs (OsGraph/SkinStore convention). The
    // LLM leg has NO fallback: LlmProviderResolver only works container-managed,
    // so Weaver must be resolved via DI — its callers (the timer listener, the
    // os:weave command) all are.

    private function providers(): LlmProviderResolver
    {
        return $this->providers;
    }

    private function conversationStore(): ConversationStore
    {
        return $this->conversation ??= new ConversationStore();
    }

    private function osGraph(): OsGraph
    {
        return $this->osGraph ??= new OsGraph();
    }

    private function graphStore(): GraphStoreInterface
    {
        return $this->graph ??= new GraphStore();
    }

    private function settings(): SettingsStoreInterface
    {
        return $this->settings ??= new SettingsStore();
    }
}
