<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\OrmBackedStore;
use Semitexa\Orm\Exception\ConnectionLostException;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Orm\Query\Operator;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Os\Application\Db\MySQL\Model\ProcessResource;
use Semitexa\Os\Domain\Model\Process;
use Semitexa\Os\Domain\Enum\ProcessStatus;

/**
 * The OS process registry — the ONE place anything doing work reports to, and
 * the ONE place the Chill "Processes" panel reads from.
 *
 * Producer contract (id is producer-chosen + namespaced, e.g. "task:<uuid>"):
 *   begin()     start/upsert a process (re-begin of a live id just refreshes it)
 *   progress()  set 0–100 (or null = indeterminate) + optional detail; bumps heartbeat
 *   heartbeat() "still alive" without new numbers
 *   complete()  terminal success   |   fail() terminal failure
 *
 * Honesty rules built in, not left to producers:
 *  - progress is clamped 0–99 while running — 100 is complete()'s to claim;
 *  - a running row whose heartbeat is older than STALL_TTL_SECONDS is demoted
 *    to 'stalled' lazily on read (no extra timer), so a dead producer's bar
 *    stops pretending within one poll.
 *
 * Whose: a process a person's app reports over the wire belongs to them
 * (started_by, via ofTheReporter()); one a PHP producer begins is the site's.
 * A person sees and reports on their own processes; the site's managers (owner,
 * admin, the desktop) see every one of the tenant's, and the site's own
 * (started by no account) only they see. Each account's ids are its own
 * namespace, so nobody can report on, or learn of, another's process by id.
 *
 * Persistence mirrors TaskStore (UUID-free manual ids, OrmManager, tenant-
 * scoped repository, readonly resource rebuilt via copy()).
 */
#[AsService]
final class ProcessRegistry
{
    use OrmBackedStore;

    /** Heartbeat silence after which a running process is demoted to stalled. */
    public const STALL_TTL_SECONDS = 30;

    /** Bounded list reads — completed processes accumulate (see TaskStore::MAX_LISTED). */
    private const MAX_LISTED = 100;

    /** Terminal rows older than this are purged opportunistically on report. */
    private const RETENTION_SECONDS = 86400;

    /** Live (running or stalled) processes one account may hold; past it the oldest is failed. */
    public const MAX_LIVE_PER_ACCOUNT = 20;

    /**
     * The account this registry reports for, or null for the site's own. Set
     * only by {@see ofTheReporter()}: a PHP producer calling the registry is
     * the site's (the task ticker and the request that touched a task write one
     * "Today's plan"), and only a wire report belongs to the person sending it.
     */
    private ?string $reporter = null;

    /**
     * A copy that begins and reports processes as the signed-in account: what
     * the report endpoint uses, so an app a person runs reports on their own
     * processes, in their own id namespace.
     */
    public function ofTheReporter(): self
    {
        $bound = clone $this;
        $bound->reporter = OsPersonalSetting::account();

        return $bound;
    }

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** Test seam — production path uses property injection. */
    public function withTenantContextStore(TenantContextStoreInterface $store): self
    {
        $this->tenantContextStore = $store;

        return $this;
    }

    public function begin(
        string $id,
        string $source,
        string $title,
        string $origin = 'internal',
        ?int $progress = null,
        ?string $detail = null,
    ): Process {
        $now = new \DateTimeImmutable();
        $existing = $this->keyed($id);
        if ($existing !== null && !$this->owns($existing)) {
            // Only a row written before the account joined the key can sit
            // under another's key; it stays theirs (CodeRabbit, os#46).
            throw new \DomainException('This process id is taken.');
        }
        if ($existing !== null) {
            // Re-begin: same producer restarting its unit of work — reset the
            // row instead of failing (idempotent upsert, no read-first needed
            // by callers).
            $restarted = $this->save($this->copy($existing, [
                'source' => $this->slug($source),
                'origin' => $this->origin($origin),
                'title' => $this->title($title),
                'status' => ProcessStatus::Running->value,
                'progress' => $this->clampRunning($progress),
                'detail' => $this->detail($detail),
                'started_at' => $now,
                'updated_at' => $now,
                'completed_at' => null,
            ]));
            $this->keepLiveWithinTheCap($restarted->getId());

            return $restarted;
        }

        $process = new Process(
            id: $this->storageKey($id),
            tenantId: $this->currentTenantId(),
            startedBy: $this->reporter,
            source: $this->slug($source),
            origin: $this->origin($origin),
            title: $this->title($title),
            status: ProcessStatus::Running->value,
            startedAt: $now,
            updatedAt: $now,
            progress: $this->clampRunning($progress),
            detail: $this->detail($detail),
        );
        $this->scoped()->insert($process);
        $this->purgeExpired();
        $this->keepLiveWithinTheCap($process->getId());

        return $process;
    }

    /** Progress update; null keeps the process indeterminate. Bumps the heartbeat. */
    public function progress(string $id, ?int $progress, ?string $detail = null): ?Process
    {
        $changes = [
            'status' => ProcessStatus::Running->value, // a stalled process that reports again is alive
            'progress' => $this->clampRunning($progress),
            'updated_at' => new \DateTimeImmutable(),
        ];
        if ($detail !== null) {
            $changes['detail'] = $this->detail($detail);
        }

        return $this->stillGoing($id, $changes);
    }

    /** "Still alive" without new numbers — keeps the stall reaper away. */
    public function heartbeat(string $id): ?Process
    {
        return $this->stillGoing($id, [
            'status' => ProcessStatus::Running->value,
            'updated_at' => new \DateTimeImmutable(),
        ]);
    }

    /**
     * A report of the reporter's own process that has not ended. One that has keeps its end: an app sends its last
     * progress and its end apart, and they may come in any order.
     *
     * @param array<string, mixed> $changes
     */
    private function stillGoing(string $id, array $changes): ?Process
    {
        $p = $this->changeWhile(
            fn (Process $now): bool => $this->owns($now) && !$now->statusEnum()->isFinal(),
            $this->storageKey($id),
            $changes,
        );

        return $p !== null && $this->owns($p) ? $p : null;
    }

    public function complete(string $id, ?string $detail = null): ?Process
    {
        return $this->finish($id, ProcessStatus::Done, $detail, progress: 100);
    }

    public function fail(string $id, ?string $detail = null): ?Process
    {
        return $this->finish($id, ProcessStatus::Failed, $detail, progress: null);
    }

    /** The reporter's own process under $id; another's, or the site's to a person, is missing. */
    public function find(string $id): ?Process
    {
        $p = $this->keyed($id);

        return $p !== null && $this->owns($p) ? $p : null;
    }

    private function keyed(string $id): ?Process
    {
        $p = $this->scoped()->findById($this->storageKey($id));

        return $p instanceof Process ? $p : null;
    }

    private function owns(Process $p): bool
    {
        return $p->getStartedBy() === $this->reporter;
    }

    /**
     * The registry view for the Processes panel, bounded: what is live
     * (running, or freshly stall-demoted where the heartbeat went silent),
     * newest first, then the newest finished rows in the room left. Finished
     * rows never push a live one out. The lazy demotion writes the row so every
     * consumer — and the producer itself — sees the same verdict.
     *
     * @return list<Process>
     */
    public function all(): array
    {
        $viewer = AuthContextStore::getUser();
        $ownOnly = null;
        if ($viewer instanceof UserPrincipal && !$viewer->user->getRole()->canManageUsers()) {
            // An editor or a member: their own processes, never the site's or a colleague's.
            $ownOnly = $viewer->user->getId();
        } elseif (!$viewer instanceof UserPrincipal && !$viewer instanceof OsDesktopPrincipal) {
            return []; // fails closed: nobody the console knows is asking
        }
        // The newest rows whose status is (Equals) or is none of (NotEquals) those given.
        $newest = function (int $limit, Operator $operator, ProcessStatus ...$statuses) use ($ownOnly): array {
            $query = $this->scoped()->query();
            if ($ownOnly !== null) {
                $query->where(ProcessResource::column('started_by'), Operator::Equals, $ownOnly);
            }
            foreach ($statuses as $status) {
                $query->where(ProcessResource::column('status'), $operator, $status->value);
            }

            /** @var list<Process> */
            return $query
                ->orderBy(ProcessResource::column('updated_at'), Direction::Desc)
                ->limit($limit)
                ->fetchAllAs(Process::class, $this->mapperRegistry());
        };
        // What still runs is listed first, so finished rows, which pile up
        // (every account's retained ones), never push a live one out.
        $live = $newest(self::MAX_LISTED, Operator::NotEquals, ProcessStatus::Done, ProcessStatus::Failed);
        $room = self::MAX_LISTED - count($live);
        $read = $live;
        if ($room > 0) {
            foreach ([ProcessStatus::Done, ProcessStatus::Failed] as $status) {
                $read = [...$read, ...$newest($room, Operator::Equals, $status)];
            }
        }
        // The reads are separate statements: a process whose status changed
        // between them comes back from more than one. The later read is the
        // newer state, so it is the one kept.
        $once = [];
        foreach ($read as $p) {
            $once[$p->getId()] = $p;
        }
        $isFinished = static fn (Process $p): bool => in_array($p->statusEnum(), [ProcessStatus::Done, ProcessStatus::Failed], true);
        $live = array_values(array_filter($once, static fn (Process $p): bool => !$isFinished($p)));
        $finished = array_values(array_filter($once, $isFinished));
        usort($finished, static fn (Process $a, Process $b): int => ($b->getUpdatedAt()?->getTimestamp() ?? 0) <=> ($a->getUpdatedAt()?->getTimestamp() ?? 0));
        $rows = [...$live, ...array_slice($finished, 0, max(0, self::MAX_LISTED - count($live)))];

        $deadline = (new \DateTimeImmutable())->getTimestamp() - self::STALL_TTL_SECONDS;
        $isSilent = static fn (Process $p): bool => $p->isRunning() && ($p->getUpdatedAt()?->getTimestamp() ?? 0) < $deadline;
        $listed = [];
        foreach ($rows as $p) {
            if ($isSilent($p)) {
                // It may have reported or ended since it was read: then it is listed as it is now.
                $p = $this->changeWhile($isSilent, $p->getId(), ['status' => ProcessStatus::Stalled->value]);
            }
            if ($p !== null) {
                $listed[] = $p;
            }
        }

        return $listed;
    }

    /**
     * @return array{id:string,started_by:?string,source:string,origin:string,title:string,status:string,status_label:string,progress:?int,detail:?string,started_at:string,updated_at:string,completed_at:?string}
     */
    public function toArray(Process $p): array
    {
        $now = new \DateTimeImmutable();

        return [
            'id' => $this->producerId($p),
            'started_by' => $p->getStartedBy(),
            'source' => $p->getSource(),
            'origin' => $p->getOrigin(),
            'title' => $p->getTitle(),
            'status' => $p->getStatus(),
            'status_label' => $p->statusEnum()->label(),
            'progress' => $p->getProgress(),
            'detail' => $p->getDetail(),
            'started_at' => ($p->getStartedAt() ?? $now)->format('c'),
            'updated_at' => ($p->getUpdatedAt() ?? $now)->format('c'),
            'completed_at' => $p->getCompletedAt()?->format('c'),
        ];
    }

    private function finish(string $id, ProcessStatus $status, ?string $detail, ?int $progress): ?Process
    {
        $p = $this->find($id);
        if ($p === null) {
            return null;
        }

        $changes = [
            'status' => $status->value,
            'progress' => $progress,
            'updated_at' => new \DateTimeImmutable(),
            'completed_at' => new \DateTimeImmutable(),
        ];
        if ($detail !== null) {
            $changes['detail'] = $this->detail($detail);
        }

        return $this->save($this->copy($p, $changes));
    }

    /**
     * An account holds at most MAX_LIVE_PER_ACCOUNT live processes: past it
     * the oldest is failed, so a member cannot fill the managers' panel (it
     * lists the newest MAX_LISTED) or the table with abandoned bars (Fable,
     * tk-os-editor-sees-own-processes). The site's own are not capped.
     */
    private function keepLiveWithinTheCap(string $justBegun): void
    {
        if ($this->reporter === null) {
            return;
        }
        // The process just begun is never the one to give way, so begin()
        // returns what storage holds (CodeRabbit, os#46).
        /** @var list<Process> $live */
        $live = $this->scoped()->query()
            ->where(ProcessResource::column('started_by'), Operator::Equals, $this->reporter)
            ->whereIn(ProcessResource::column('status'), [ProcessStatus::Running->value, ProcessStatus::Stalled->value])
            ->orderBy(ProcessResource::column('updated_at'), Direction::Desc)
            ->fetchAllAs(Process::class, $this->mapperRegistry());
        $others = array_values(array_filter($live, static fn (Process $p): bool => $p->getId() !== $justBegun));
        foreach (array_slice($others, self::MAX_LIVE_PER_ACCOUNT - 1) as $old) {
            // Only the run read above: one that ended since keeps its end, and one begun again is a new run (CodeRabbit, os#46).
            $this->changeWhile(
                static fn (Process $now): bool => !$now->statusEnum()->isFinal() && $now->getStartedAt() == $old->getStartedAt(),
                $old->getId(),
                [
                    'status' => ProcessStatus::Failed->value,
                    'detail' => 'Too many processes at once',
                    'updated_at' => new \DateTimeImmutable(),
                    'completed_at' => new \DateTimeImmutable(),
                ],
            );
        }
    }

    /**
     * Terminal and stalled rows past retention are deleted opportunistically when new work
     * begins — the registry is a live panel, not an audit log (traces are).
     * Best-effort: a failure here must never break a producer's report.
     */
    private function purgeExpired(): void
    {
        try {
            $cutoff = (new \DateTimeImmutable())
                ->modify('-' . self::RETENTION_SECONDS . ' seconds')
                ->format('Y-m-d H:i:s');
            $this->orm()->getQueryAdapter()->execute(
                'DELETE FROM `os_process`
                  WHERE tenant_id = :tenant_id
                    AND status IN (:done, :failed, :stalled)
                    AND updated_at < :cutoff',
                [
                    'tenant_id' => $this->currentTenantId(),
                    'done' => ProcessStatus::Done->value,
                    'failed' => ProcessStatus::Failed->value,
                    'stalled' => ProcessStatus::Stalled->value,
                    'cutoff' => $cutoff,
                ],
            );
        } catch (\Throwable $e) {
            $this->rethrowIfTheTransactionIsGone($e);
            // best-effort housekeeping
        }
    }

    /**
     * A best-effort write still may not hide that it ended the caller's
     * transaction: on a deadlock or a lost connection the server has already
     * rolled it back, and swallowed, the rest of the unit would run outside it
     * (tk-getadapter-writes-escape-transactions). Outside a transaction the
     * write stays best-effort.
     */
    private function rethrowIfTheTransactionIsGone(\Throwable $e): void
    {
        // Not a lock wait or a query timeout: MySQL rolls back only that statement there.
        if (($e instanceof DeadlockException || $e instanceof ConnectionLostException) && $this->orm()->getTransactionManager()->isActive()) {
            throw $e;
        }
    }

    /** Running progress is capped at 99 — 100 belongs to complete() alone. */
    private function clampRunning(?int $progress): ?int
    {
        return $progress === null ? null : max(0, min(99, $progress));
    }

    /**
     * The tenant-prefixed PK actually stored. The bare PK is table-global while
     * every read is tenant-filtered, so two tenants reusing one deterministic
     * producer id ("tasks:today:<date>") would collide on insert AND be
     * invisible to each other's find() — prefixing keeps the producer contract
     * ("my id, my namespace") true per tenant. The account that reports ('-'
     * for the site's own) is the second part, so the contract also holds per
     * person: a producer id reaches only the reporter's own process.
     * 64 (tenant) + 1 + 64 (account) + 1 + 128 (id) fits the 260-char column.
     */
    private function storageKey(string $id): string
    {
        $id = trim($id);
        if ($id === '') {
            throw new \InvalidArgumentException('Process id must not be empty.');
        }

        return $this->currentTenantId() . '|' . ($this->reporter ?? '-') . '|' . mb_substr($id, 0, 128);
    }

    /**
     * The producer-facing id — the storage key with its prefixes stripped. A
     * row written before the account joined the key (`<tenant>|<id>`, no
     * owner) keeps its id as it was.
     */
    private function producerId(Process $p): string
    {
        $parts = explode('|', $p->getId(), 3);
        if (count($parts) === 3 && $parts[1] === ($p->getStartedBy() ?? '-')) {
            return $parts[2];
        }

        return count($parts) >= 2 ? substr($p->getId(), strlen($parts[0]) + 1) : $p->getId();
    }

    private function slug(string $source): string
    {
        $source = trim($source);

        return mb_substr($source !== '' ? $source : 'unknown', 0, 64);
    }

    private function origin(string $origin): string
    {
        return in_array($origin, ['internal', 'external', 'native'], true) ? $origin : 'internal';
    }

    private function title(string $title): string
    {
        $title = trim($title);

        return mb_substr($title !== '' ? $title : 'Working…', 0, 255);
    }

    private function detail(?string $detail): ?string
    {
        if ($detail === null) {
            return null;
        }
        $detail = trim($detail);

        return $detail === '' ? null : mb_substr($detail, 0, 255);
    }

    /**
     * Changes a process while $holds is true of it as it is in the table now, not as somebody read it before: it is
     * read again under a lock, in the transaction of the write. Returns what the table then has, null for no such row.
     *
     * @param \Closure(Process): bool $holds
     * @param array<string, mixed> $changes
     */
    private function changeWhile(\Closure $holds, string $storageKey, array $changes): ?Process
    {
        return $this->orm()->getTransactionManager()->runWithRetry(function () use ($holds, $storageKey, $changes): ?Process {
            $now = $this->scoped()->query()
                ->where(ProcessResource::column('id'), Operator::Equals, $storageKey)
                ->forUpdate()
                ->fetchOneAs(Process::class, $this->mapperRegistry());
            if (!$now instanceof Process) {
                return null;
            }

            return $holds($now) ? $this->save($this->copy($now, $changes)) : $now;
        });
    }

    private function save(Process $p): Process
    {
        $this->scoped()->update($p);

        return $p;
    }

    /**
     * @param array<string, mixed> $ch keyed as the row was — translated once here
     */
    private function copy(Process $p, array $ch): Process
    {
        $renamed = [];
        foreach ($ch as $key => $value) {
            $renamed[match ($key) {
                'started_at' => 'startedAt',
                'updated_at' => 'updatedAt',
                'completed_at' => 'completedAt',
                default => $key,
            }] = $value;
        }

        return $p->with($renamed);
    }

    /** Repository bound to the ambient tenant — the ORM gate filters every query. */
    private function scoped(): DomainRepository
    {
        return $this->domainRepository(ProcessResource::class, Process::class)->forTenant($this->currentTenantId());
    }

    private function currentTenantId(): string
    {
        $context = isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null;

        return TenantContextAccess::tenantIdOrDefault($context);
    }
}
