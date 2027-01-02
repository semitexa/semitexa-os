<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Application\Service\OrmBackedStore;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\LikePattern;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Os\Application\Db\MySQL\Mapper\ConversationTurnMapper;
use Semitexa\Os\Application\Db\MySQL\Model\ConversationTurnResource;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;
use Semitexa\Os\Domain\Model\ConversationTurn;

/**
 * The full dialog transcript — every turn of the conversation between the user
 * and the OS, both sides, in order, persisted in the database
 * (`os_conversation_turn`).
 *
 * Distinct from {@see OsSessionStore}, which keeps a small ring buffer of
 * *meaningful outcomes* for the Awakening State Snapshot and the suggestion
 * engine. This store keeps the whole conversation — user intents AND assistant
 * replies, across every decision type (answer / ask / refuse / confirm /
 * executed / open-dialog / error) — so nothing said is lost.
 *
 * Turns are keyed by a UUIDv7 whose millisecond timestamp prefix makes id order
 * chronological, so the transcript reads back in sequence.
 *
 * Each account has its own conversation (tk-os-console-private-per-user): every
 * read and write runs in the owner scope of {@see currentOwner()}. With no
 * account on the request (a desktop whose sign-in is off) that is
 * {@see SITE_OWNER}. Turns kept from before turns had an owner go, the first
 * time one of them opens the conversation, to the site's owner or an admin, or
 * to the desktop: whoever the console served then. Nobody else ever sees them.
 *
 * @phpstan-type Turn array{at: string, role: string, text: string, meta: array<string, mixed>}
 * @phpstan-type SpokenTurn array{id: string, role: string, text: string, ref: string, asked: string, ran: ?string}
 */
#[AsService]
final class ConversationStore
{
    use OrmBackedStore;

    public const ROLE_USER = 'user';
    public const ROLE_ASSISTANT = 'assistant';

    /**
     * Hard cap on turns returned by a single {@see turns()} call — the
     * transcript is unbounded and this runs in a Swoole worker, so no request
     * may load the whole history into memory. Generous enough for any UI
     * transcript view; the true total is available via {@see count()}.
     */
    private const MAX_RETURNED = 500;

    /** How many of the turns under one mark are looked through for its question: a message that was sent again has more than one answer. */
    private const UNDER_ONE_MARK = 30;

    /** The owner of the conversation when no account is on the request: a desktop whose sign-in is off. */
    public const SITE_OWNER = 'os-desktop';

    /**
     * The tenants whose shared turns this worker already gave an owner, per
     * database. Keyed by the OrmManager itself, weakly: a manager that is gone
     * takes its entries with it, so a new one that reuses its object id does
     * not inherit them (CodeRabbit, os#45).
     *
     * @var \WeakMap<OrmManager, array<string, true>>|null
     */
    private static ?\WeakMap $claimed = null;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /**
     * Ambient-tenant seam (coroutine-local): resolved AT CALL TIME so this
     * worker-scoped singleton stays per-request-correct without becoming
     * execution-scoped. Mirrors CalendarEventDbRepository.
     */
    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** Test seam — production path uses property injection. */
    public function withTenantContextStore(TenantContextStoreInterface $store): self
    {
        $this->tenantContextStore = $store;

        return $this;
    }

    /**
     * Append one turn. Empty text is ignored. Best-effort — persistence must
     * never break the loop.
     *
     * @param array<string, mixed> $meta
     * @return string the persisted turn's id, or '' if the text was empty or the
     *         write failed — callers that ask for what was said before "this exact
     *         turn" later ({@see ConversationMemory::before()}) take '' as "it is
     *         not there", not as an error to surface — persistence here is
     *         best-effort by design.
     */
    public function append(string $role, string $text, array $meta = []): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        return $this->appendAs($this->scoped(), $role, $text, $meta);
    }

    /**
     * Append a turn to one account's conversation, for a caller with no
     * request of that account: the weaver tells each person what it wove
     * from their own turns.
     *
     * @param array<string, mixed> $meta
     */
    public function appendFor(string $owner, string $role, string $text, array $meta = []): string
    {
        $text = trim($text);
        if ($text === '' || $owner === '') {
            return '';
        }

        return $this->appendAs($this->repository()->forTenant($this->currentTenantId())->forOwner($owner), $role, $text, $meta);
    }

    /** @param array<string, mixed> $meta */
    private function appendAs(DomainRepository $scoped, string $role, string $text, array $meta): string
    {
        $id = Uuid7::generate();
        try {
            // Empty again, the chat was cleared while this answer was on its way: the words it answers stay gone.
            if (($meta['asked'] ?? '') !== '' && $this->latestId() === '') {
                $meta['asked'] = '';
            }
            $scoped->insert(new ConversationTurn(
                id: $id,
                tenantId: $this->currentTenantId(),
                role: $role === self::ROLE_USER ? self::ROLE_USER : self::ROLE_ASSISTANT,
                text: $text,
                meta: $meta,
                createdAt: new \DateTimeImmutable(),
                // Stamped by the owner scope, whatever is said here.
                ownerId: null,
            ));
        } catch (\Throwable $e) {
            // Persistence stays best-effort — a DB hiccup must never break the
            // conversation loop — but a dropped turn leaves a silent GAP in the
            // transcript (a user intent or an assistant reply the record never
            // shows). Log the drop so the gap is detectable; the loop proceeds.
            FallbackErrorLogger::log('Conversation transcript turn dropped', [
                'role' => $role,
                'chars' => strlen($text),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return '';
        }

        return $id;
    }

    /**
     * The most-recent turns, oldest → newest (chronological). The transcript
     * grows without bound and this serves a request path inside a Swoole
     * worker, so the fetch is ALWAYS bounded: `$limit` is clamped to
     * {@see MAX_RETURNED}, and `0` (an unspecified request) means "the recent
     * window", NOT "every turn ever" — an unbounded fetch would OOM the worker
     * as the dialog grows. {@see count()} still reports the true total, so a
     * caller can show "recent N of total".
     *
     * @return list<Turn>
     */
    public function turns(int $limit = 0): array
    {
        $effective = ($limit > 0 && $limit < self::MAX_RETURNED) ? $limit : self::MAX_RETURNED;

        // Most-recent N via id DESC + limit, then flip back to chronological.
        $rows = $this->scoped()->query()
            ->orderBy(ConversationTurnResource::column('id'), Direction::Desc)
            ->limit($effective)
            ->fetchAllAs(ConversationTurn::class, $this->mapperRegistry());
        $rows = array_reverse($rows);

        return array_map(
            static fn (ConversationTurn $row): array => [
                'at' => ($row->getCreatedAt() ?? new \DateTimeImmutable())->format('c'),
                'role' => $row->getRole(),
                'text' => $row->getText(),
                'meta' => $row->getMeta(),
            ],
            $rows,
        );
    }

    /**
     * Takes the question this person was asked under the page's mark $question, for the yes that came under $yes: once.
     * A page whose answer was lost says yes again, and so does a second tab. What one yes has begun no other begins.
     *
     * @param list<array{skill: string, arguments: array<string, mixed>}> $to what the yes is to, each with its values: it has to
     *        be what was asked, or the question waits on
     * @return WaitingStep|null what the yes goes on from; null for a question that keeps nothing, and where none is named
     * @throws QuestionAnsweredException when a yes has come before, with the mark of that one; and when nothing there asks
     *         for this one: the question is gone, and nothing says whether it has had its yes, or it was another
     */
    public function answer(string $question, string $yes, array $to): ?WaitingStep
    {
        if ($question === '') {
            return null;
        }
        $asked = $this->asked($question, $to) ?? throw new QuestionAnsweredException(null);
        $meta = $asked->getMeta();
        $mine = ['id' => $asked->getId(), 'tenant_id' => $this->currentTenantId(), 'owner_id' => self::currentOwner()];
        // In one statement: of two at once, one is the first. Nothing but a yes is ever written over a turn, so what
        // was read above is there still, or a yes is.
        $taken = $this->orm()->getQueryAdapter()->execute(
            'UPDATE `os_conversation_turn` SET `meta_json` = :next WHERE `id` = :id AND `tenant_id` = :tenant_id AND `owner_id` = :owner_id AND `meta_json` NOT LIKE :answered',
            ['next' => ConversationTurnMapper::encode(['yes' => $yes] + $meta), 'answered' => '{"yes":%'] + $mine,
        )->rowCount;
        if ($taken === 1) {
            return WaitingStep::from($meta['waiting'] ?? null);
        }
        $before = $this->asked($question, $to)?->getMeta()['yes'] ?? '';

        throw new QuestionAnsweredException(is_string($before) ? $before : '');
    }

    /** @param list<array{skill: string, arguments: array<string, mixed>}> $to */
    private static function asks(mixed $question, array $to): bool
    {
        if (!is_array($question)) {
            return false;
        }
        $chain = $question['pipeline'] ?? [];

        return SkillTrail::sameArguments($chain === [] ? [['skill' => $question['skill'] ?? '', 'arguments' => $question['arguments'] ?? []]] : $chain, $to);
    }

    /**
     * The newest question for $to under this mark in this person's own conversation. A message that was sent again may have
     * brought two questions, and the page shows one of them.
     *
     * @param list<array{skill: string, arguments: array<string, mixed>}> $to
     * @phpstan-impure another request may write or clear it between two looks
     */
    private function asked(string $mark, array $to): ?ConversationTurn
    {
        /** @var list<ConversationTurn> $lately */
        $lately = $this->scoped()->query()
            ->whereLike(ConversationTurnResource::column('meta_json'), LikePattern::contains('"ref":"' . $mark . '"'))
            ->orderBy(ConversationTurnResource::column('id'), Direction::Desc)
            ->limit(self::UNDER_ONE_MARK)
            ->fetchAllAs(ConversationTurn::class, $this->mapperRegistry());

        return array_find($lately, static fn (ConversationTurn $turn): bool => ($turn->getMeta()['ref'] ?? '') === $mark
            && ($turn->getMeta()['decision'] ?? '') === IntentDecision::NeedsConfirmation->value
            && self::asks($turn->getMeta()['question'] ?? null, $to));
    }

    public function count(): int
    {
        return $this->scoped()->query()->count();
    }

    /**
     * The id of the newest turn (UUIDv7, so lexicographically latest = newest),
     * or '' if there are none. Used to seed the proactive-poll cursor so old
     * messages are never replayed as toasts.
     */
    public function latestId(): string
    {
        /** @var list<ConversationTurn> $rows */
        $rows = $this->scoped()->query()
            ->orderBy(ConversationTurnResource::column('id'), Direction::Desc)
            ->limit(1)
            ->fetchAllAs(ConversationTurn::class, $this->mapperRegistry());

        return isset($rows[0]) ? $rows[0]->getId() : '';
    }

    /**
     * Turns created AFTER $afterId (UUIDv7 cursor, '' = from the beginning) and before $beforeId ('' = to the end),
     * oldest → newest, of the current account's conversation: the OLDEST $limit of them, the summary fold's read.
     *
     * @return list<SpokenTurn>
     */
    public function turnsAfter(string $afterId, int $limit = 20, string $beforeId = ''): array
    {
        return self::spoken($this->after($this->scoped(), $afterId, $limit, beforeId: $beforeId));
    }

    /**
     * The NEWEST $limit of the same turns, oldest → newest: what the model is shown word for word.
     *
     * @return list<SpokenTurn>
     */
    public function newestAfter(string $afterId, int $limit, string $beforeId = ''): array
    {
        return self::spoken($this->after($this->scoped(), $afterId, $limit, beforeId: $beforeId, from: Direction::Desc));
    }

    /**
     * What was said, and which message it is about: its mark (`ref`, '' = none) and its words (`asked`), those of the
     * turn itself or of the message it answers. '' = the turn answers nothing, is from before answers kept them, or its
     * message was cleared before it came. `ran` is the skill the answer comes from ('' = several), null when it comes from none.
     *
     * @param list<array{id: string, at: string, role: string, text: string, meta: array<string, mixed>, owner: string}> $turns
     * @return list<SpokenTurn>
     */
    private static function spoken(array $turns): array
    {
        return array_map(static function (array $turn): array {
            $ref = $turn['meta']['ref'] ?? '';
            $asked = $turn['role'] === self::ROLE_USER ? $turn['text'] : $turn['meta']['asked'] ?? '';
            $skill = $turn['meta']['skill'] ?? '';
            $ran = in_array($turn['meta']['decision'] ?? '', [IntentDecision::Executed->value, IntentDecision::OpenDialog->value], true);

            return [
                'id' => $turn['id'], 'role' => $turn['role'], 'text' => $turn['text'],
                'ref' => is_string($ref) ? $ref : '', 'asked' => is_string($asked) ? $asked : '',
                'ran' => $ran ? (is_string($skill) ? $skill : '') : null,
            ];
        }, $turns);
    }

    /**
     * The weaver's read: the next turns of the site after $afterId, in id
     * order, that belong to one person — the batch ends where another
     * person's turn begins — each with its owner. The weaver runs on a timer
     * with no account and keeps one cursor over every conversation of the
     * site, so it reads across owners; it weaves the batch for, and tells what
     * it noticed to, that one person. A turn kept from before turns had an
     * owner is left out: the weaver had already read it then.
     *
     * @return list<array{id: string, at: string, role: string, text: string, meta: array<string, mixed>, owner: string}>
     */
    public function nextTurnsOfOneOwner(string $afterId, int $limit = 20): array
    {
        $all = $this->repository()->forTenant($this->currentTenantId())->acrossOwners(SystemScopeToken::issue());
        $turns = [];
        // Turns with no owner are left out in the query, not after it: a window
        // of them alone would read as nothing to weave and hold the cursor (Fable).
        foreach ($this->after($all, $afterId, $limit, ownedOnly: true) as $turn) {
            if ($turns !== [] && $turn['owner'] !== $turns[0]['owner']) {
                break;
            }
            $turns[] = $turn;
        }

        return $turns;
    }

    /**
     * @param Direction $from which end of them the $limit is counted from; they come oldest → newest either way
     * @return list<array{id: string, at: string, role: string, text: string, meta: array<string, mixed>, owner: string}>
     */
    private function after(DomainRepository $scoped, string $afterId, int $limit, bool $ownedOnly = false, string $beforeId = '', Direction $from = Direction::Asc): array
    {
        $query = $scoped->query();
        if ($ownedOnly) {
            $query = $query->whereNotNull(ConversationTurnResource::column('owner_id'));
        }
        if ($afterId !== '') {
            $query = $query->where(ConversationTurnResource::column('id'), Operator::GreaterThan, $afterId);
        }
        if ($beforeId !== '') {
            // Up to the end of its millisecond, the first 13 characters: the ids of one millisecond are in no order.
            $query = $query->where(ConversationTurnResource::column('id'), Operator::LessThan, substr($beforeId, 0, 13) . '-8')
                ->where(ConversationTurnResource::column('id'), Operator::NotEquals, $beforeId);
        }

        /** @var list<ConversationTurn> $rows */
        $rows = $query
            ->orderBy(ConversationTurnResource::column('id'), $from)
            ->limit(max(1, $limit))
            ->fetchAllAs(ConversationTurn::class, $this->mapperRegistry());

        return array_map(
            static fn (ConversationTurn $row): array => [
                'id' => $row->getId(),
                'at' => ($row->getCreatedAt() ?? new \DateTimeImmutable())->format('c'),
                'role' => $row->getRole(),
                'text' => $row->getText(),
                'meta' => $row->getMeta(),
                'owner' => $row->getOwnerId() ?? '',
            ],
            $from === Direction::Desc ? array_reverse($rows) : $rows,
        );
    }

    /**
     * Proactive assistant turns (meta.proactive === true) created AFTER $afterId,
     * oldest → newest. This is how the assistant "speaks first": a background job
     * appends a proactive turn, the shell polls /os/proactive and surfaces it.
     *
     * @return list<array{id: string, text: string, meta: array<string, mixed>}>
     */
    public function proactiveAfter(string $afterId, int $scan = 40): array
    {
        /** @var list<ConversationTurn> $rows */
        $rows = $this->scoped()->query()
            ->orderBy(ConversationTurnResource::column('id'), Direction::Desc)
            ->limit($scan)
            ->fetchAllAs(ConversationTurn::class, $this->mapperRegistry());

        $out = [];
        foreach (array_reverse($rows) as $row) {
            if ($afterId !== '' && strcmp($row->getId(), $afterId) <= 0) {
                continue;
            }
            $meta = $row->getMeta();
            if (($meta['proactive'] ?? false) !== true) {
                continue;
            }
            $out[] = ['id' => $row->getId(), 'text' => $row->getText(), 'meta' => $meta];
        }

        return $out;
    }

    /**
     * Start a fresh conversation — remove every turn of the current account's. One bulk DELETE,
     * not a full fetch + a delete per row: the transcript is unbounded, so the
     * old row-by-row path materialised the entire history and issued N delete
     * queries. `os_conversation_turn` is not live-scope-bound (no
     * `#[WatchScopes]`), so no invalidation is skipped by going direct.
     */
    public function clear(): void
    {
        // Tenant-filtered bulk DELETE — a raw unscoped DELETE would wipe EVERY
        // tenant's transcript. `os_conversation_turn` is not live-scope-bound
        // (no #[WatchScopes]), so no invalidation is skipped by going direct.
        // The owner too: one person clearing their conversation clears no one else's.
        $this->claimShared();
        $this->orm()->getQueryAdapter()->execute(
            'DELETE FROM `os_conversation_turn` WHERE `tenant_id` = :tenant_id AND `owner_id` = :owner_id',
            ['tenant_id' => $this->currentTenantId(), 'owner_id' => self::currentOwner()],
        );
    }

    /**
     * The account whose conversation this request reads and writes:
     * the signed-in account, or {@see SITE_OWNER} with none.
     */
    public static function currentOwner(): string
    {
        return OsPersonalSetting::account() ?? self::SITE_OWNER;
    }

    /** Repository bound to the ambient tenant and the current owner — the ORM gate filters every query. */
    private function scoped(): DomainRepository
    {
        $this->claimShared();

        return $this->repository()->forTenant($this->currentTenantId())->forOwner(self::currentOwner());
    }

    /**
     * Give the turns kept from before turns had an owner to whoever the
     * console served then: the site's owner or an admin of it
     * ({@see OsPersonalSetting::mayTakeForGood()}), or whoever is at a desktop without sign-in. The
     * first of them to open the conversation takes them; an editor or a member
     * never does. Once per tenant per worker: after it, no turn is left
     * without an owner and the UPDATE matches nothing.
     */
    private function claimShared(): void
    {
        $tenant = $this->currentTenantId();
        $orm = $this->orm();
        self::$claimed ??= new \WeakMap();
        // With no account it is the person at their own machine; elsewhere it is work nobody asked for just then, a timer's.
        $may = OsPersonalSetting::account() === null ? OsAuthPolicy::isOnesOwnMachine() : OsPersonalSetting::mayTakeForGood(TenantContextAccess::tenantId($this->tenantContext()));
        if (isset(self::$claimed[$orm][$tenant]) || !$may) {
            return;
        }
        try {
            $this->orm()->getQueryAdapter()->execute(
                'UPDATE `os_conversation_turn` SET `owner_id` = :owner_id WHERE `tenant_id` = :tenant_id AND `owner_id` IS NULL',
                ['owner_id' => self::currentOwner(), 'tenant_id' => $tenant],
            );
            // Not inside a caller's transaction: a rollback would undo the UPDATE
            // and leave this worker sure it had run (Fable).
            if (!$orm->getTransactionManager()->isActive()) {
                self::$claimed[$orm] = (self::$claimed[$orm] ?? []) + [$tenant => true];
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Conversation turns kept from before could not be given an owner', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The current tenant id, or the 'default' sentinel for the
     * default/single-tenant context — never null, so the fail-closed tenant
     * filter always binds a concrete value (CalendarEventDbRepository convention).
     */
    private function currentTenantId(): string
    {
        return TenantContextAccess::tenantIdOrDefault($this->tenantContext());
    }

    private function tenantContext(): ?TenantContextInterface
    {
        return isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null;
    }

    private function repository(): DomainRepository
    {
        return $this->domainRepository(ConversationTurnResource::class, ConversationTurn::class);
    }
}
