<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Application\Service\ConversationSummaryStore;
use Semitexa\Os\Application\Service\SkillTrail;
use Semitexa\Os\Application\Service\WaitingStep;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;
use Semitexa\Os\Domain\Model\ConversationSummary;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Each account has its own conversation (tk-os-console-private-per-user). The
 * turns kept from before turns had an owner go to whoever the console served
 * then: the site's owner or an admin, or the desktop; never to an editor or a
 * member.
 */
final class ConversationPerAccountTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

    private OrmManager $orm;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        foreach (['SEMITEXA_WINDOW_MODE' => 'web', 'SEMITEXA_OS_AUTH' => ''] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv("{$name}={$value}");
        }
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    #[Test]
    public function each_account_reads_and_clears_only_its_own_conversation(): void
    {
        $store = $this->store();

        $this->signIn('anna', UserRole::Editor);
        $annaFirst = $store->append(ConversationStore::ROLE_USER, 'anna asks');
        $this->signIn('bohdan', UserRole::Member);
        $store->append(ConversationStore::ROLE_USER, 'bohdan asks');
        $store->append(ConversationStore::ROLE_ASSISTANT, 'bohdan is answered');

        // Two turns in one millisecond have no order of their own: which ones, not in what order.
        self::assertEqualsCanonicalizing(['bohdan asks', 'bohdan is answered'], self::texts($store->turns()));
        self::assertSame(2, $store->count());
        $bohdanLast = $store->latestId();
        self::assertNotSame('', $bohdanLast);

        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['anna asks'], self::texts($store->turns()));
        self::assertSame(['anna asks'], self::texts($store->turnsAfter('', 20)), 'the summary fold reads her turns only');
        self::assertNotSame('', $annaFirst);
        self::assertSame($annaFirst, $store->latestId(), 'her newest turn, not his');

        $store->clear();
        self::assertSame([], $store->turns());
        $this->signIn('bohdan', UserRole::Member);
        self::assertSame(2, $store->count(), 'anna clearing hers cleared none of bohdan\'s');
    }

    /** A yes is to a question of their own conversation: somebody else's brings neither their words nor their results, and has its own yes yet. */
    #[Test]
    public function a_question_waits_for_the_yes_of_whoever_was_asked(): void
    {
        $store = $this->store();
        $step = new WaitingStep('asked-of-anna', new SkillTrail());
        $supper = ['skill' => 'calendar-create', 'arguments' => ['title' => 'Supper']];

        $this->signIn('anna', UserRole::Admin);
        $store->append(ConversationStore::ROLE_ASSISTANT, 'May I?', ['ref' => 'm-1', 'decision' => 'needs_confirmation', 'question' => $supper, 'waiting' => $step->toArray()]);
        $store->append(ConversationStore::ROLE_ASSISTANT, 'Hello.', ['ref' => 'm-2', 'decision' => 'answer']);

        $this->signIn('bohdan', UserRole::Admin);
        self::assertNull(self::yesTo($store, 'm-1', 'y-1', $supper));

        $this->signIn('anna', UserRole::Admin);
        self::assertNull(self::yesTo($store, 'm-2', 'y-2', $supper), 'no question');
        self::assertNull($store->answer('', 'y-2', [$supper]), 'none is named');
        self::assertSame('asked-of-anna', $store->answer('m-1', 'y-3', [$supper])?->turnId);
        self::assertSame('y-3', $store->turns()[0]['meta']['yes'] ?? null);
        self::assertSame('y-3', self::yesTo($store, 'm-1', 'y-4', $supper));
    }

    /** The first answer to a message that was sent again came last, with a question of its own. */
    #[Test]
    public function of_two_questions_under_one_mark_the_yes_is_to_the_one_it_names(): void
    {
        $store = $this->store();
        $this->signIn('anna', UserRole::Admin);
        $supper = ['skill' => 'calendar-create', 'arguments' => ['title' => 'Supper']];
        $dinner = ['skill' => 'calendar-create', 'arguments' => ['title' => 'Dinner']];
        foreach ([$supper, $dinner] as $question) {
            $store->append(ConversationStore::ROLE_ASSISTANT, 'May I?', ['ref' => 'm-1', 'decision' => 'needs_confirmation', 'question' => $question]);
        }

        $store->answer('m-1', 'y-1', [$supper]);

        self::assertSame('y-1', self::yesTo($store, 'm-1', 'y-2', $supper));
        $store->answer('m-1', 'y-3', [$dinner]);
        self::assertSame('y-3', self::yesTo($store, 'm-1', 'y-4', $dinner));
    }

    /**
     * The yes that came before this one, for a question that waits for none; null where there is no such question.
     *
     * @param array{skill: string, arguments: array<string, mixed>} $to
     */
    private static function yesTo(ConversationStore $store, string $question, string $yes, array $to): ?string
    {
        try {
            $store->answer($question, $yes, [$to]);
        } catch (QuestionAnsweredException $e) {
            return $e->yes;
        }
        self::fail('the yes was taken');
    }

    #[Test]
    public function the_turns_kept_from_before_go_to_the_owner_or_an_admin_never_to_an_editor(): void
    {
        $store = $this->store();
        $this->legacyTurn('00000000-0000-7000-8000-000000000001', 'said before accounts');

        $this->signIn('anna', UserRole::Editor);
        self::assertSame([], $store->turns(), 'an editor does not see them');
        $this->signIn('bohdan', UserRole::Member);
        self::assertSame([], $store->turns(), 'nor a member');

        $this->signIn('olena', UserRole::Admin);
        self::assertSame(['said before accounts'], self::texts($store->turns()), 'the first admin to open the conversation takes them');
        $this->signIn('oksana', UserRole::Admin);
        self::assertSame([], $store->turns(), 'and they are hers, not every admin\'s');
    }

    /** A desktop asks nobody at it to sign in, and everybody from another machine: what was said at it is not for the first admin among those. */
    #[Test]
    public function the_turns_kept_from_before_on_a_desktop_stay_with_whoever_is_at_it(): void
    {
        putenv('SEMITEXA_WINDOW_MODE=os');
        $store = $this->store();
        $this->legacyTurn('00000000-0000-7000-8000-000000000001', 'said at the desk');

        $this->signIn('olena', UserRole::Owner);
        self::assertSame([], $store->turns());

        AuthContextStore::clear();
        self::assertSame(['said at the desk'], self::texts($store->turns()));
    }

    /** The server's owner opens every site of it. What was said on one of them is for its own people. */
    #[Test]
    public function the_turns_kept_from_before_on_one_of_several_sites_wait_for_an_admin_of_it(): void
    {
        $site = new class implements TenantContextInterface {
            public function getTenantId(): string { return 'clinic'; }
            public function isDefault(): bool { return false; }
            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
            public function hasLayer(TenantLayerInterface $layer): bool { return false; }
        };
        $tenants = $this->createStub(TenantContextStoreInterface::class);
        $tenants->method('tryGet')->willReturn($site);
        $store = $this->store()->withTenantContextStore($tenants);
        $this->turnOf('00000000-0000-7000-8000-000000000001', null, 'said at the clinic', 'clinic');

        $this->signIn('oksana', UserRole::Owner, '');
        self::assertSame([], $store->turns());

        $this->signIn('olena', UserRole::Admin, 'clinic');
        self::assertSame(['said at the clinic'], self::texts($store->turns()));
    }

    #[Test]
    public function with_no_account_the_desktop_has_one_conversation_and_takes_the_turns_kept_from_before(): void
    {
        putenv('SEMITEXA_WINDOW_MODE=os');
        $store = $this->store();
        $this->legacyTurn('00000000-0000-7000-8000-000000000001', 'said before accounts');

        AuthContextStore::setUser(new OsDesktopPrincipal());
        self::assertSame(['said before accounts'], self::texts($store->turns()));
        $store->append(ConversationStore::ROLE_USER, 'at the desk');
        AuthContextStore::clear();
        self::assertSame(['said before accounts', 'at the desk'], self::texts($store->turns()), 'the public shell, seeing nobody, reads the same conversation');
    }

    /** A scheduled task of a site reports to the console with nobody signed in. */
    #[Test]
    public function a_timer_s_report_on_a_site_does_not_take_the_turns_kept_from_before(): void
    {
        $store = $this->store();
        $this->legacyTurn('00000000-0000-7000-8000-000000000001', 'said before accounts');

        AuthContextStore::clear();
        $store->append(ConversationStore::ROLE_ASSISTANT, 'the nightly task is done');
        self::assertSame(['the nightly task is done'], self::texts($store->turns()));

        $this->signIn('anna', UserRole::Owner);
        self::assertSame(['said before accounts'], self::texts($store->turns()));
    }

    #[Test]
    public function the_weaver_reads_one_person_at_a_time_and_tells_them_what_it_noticed(): void
    {
        $store = $this->store();
        // Ids in the order said: two turns in one millisecond have no order of their own.
        $this->turnOf('00000000-0000-7000-8000-000000000001', 'anna', 'anna 1');
        $this->turnOf('00000000-0000-7000-8000-000000000002', 'anna', 'anna 2');
        $this->turnOf('00000000-0000-7000-8000-000000000003', 'bohdan', 'bohdan 1');
        $this->turnOf('00000000-0000-7000-8000-000000000004', 'anna', 'anna 3');

        AuthContextStore::clear(); // the weaver runs on a timer, with no account
        $first = $store->nextTurnsOfOneOwner('', 12);
        self::assertSame(['anna 1', 'anna 2'], self::texts($first), 'the batch ends where another person\'s turn begins');
        self::assertSame(['anna', 'anna'], array_column($first, 'owner'));
        $second = $store->nextTurnsOfOneOwner($first[1]['id'], 12);
        self::assertSame(['bohdan 1'], self::texts($second));

        $store->appendFor('bohdan', ConversationStore::ROLE_ASSISTANT, 'I noticed bohdan', ['proactive' => true]);
        $this->signIn('bohdan', UserRole::Member);
        self::assertSame(['bohdan 1', 'I noticed bohdan'], self::texts($store->turns()));
        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['anna 1', 'anna 2', 'anna 3'], self::texts($store->turns()), 'what was told to bohdan is not in anna\'s conversation');
    }

    /**
     * A window of turns kept from before, with no owner, is not read as
     * nothing to weave: the owned turn after it still comes (Fable: the
     * cursor held behind them until an admin opened the chat).
     */
    #[Test]
    public function the_weaver_is_not_held_behind_turns_with_no_owner(): void
    {
        $store = $this->store();
        for ($i = 1; $i <= 25; $i++) {
            $this->legacyTurn(sprintf('00000000-0000-7000-8000-%012d', $i), 'old ' . $i);
        }
        $this->turnOf('00000000-0000-7000-8000-000000000099', 'anna', 'anna 1');

        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: 'w', email: 'w@example.test', passwordHash: 'x', tenantId: 'default', role: UserRole::Member)));
        AuthContextStore::clear();
        self::assertSame(['anna 1'], self::texts($store->nextTurnsOfOneOwner('', 20)));
    }

    #[Test]
    public function no_two_accounts_share_a_summary_id(): void
    {
        // The tenant's length leads, so a ':' in either part cannot make two pairs one id.
        self::assertSame('3:a:b:c', ConversationSummary::idFor('a:b', 'c'));
        self::assertSame('1:a:b:c', ConversationSummary::idFor('a', 'b:c'));
        // The longest pair (64 + 64) is '64:' + 64 + ':' + 64 = 132, inside the 140 of the id column.
        self::assertSame('64:' . str_repeat('t', 64) . ':' . str_repeat('o', 64), ConversationSummary::idFor(str_repeat('t', 64), str_repeat('o', 64)));
    }

    /** The rolling summary of a conversation is that account's too. */
    #[Test]
    public function each_account_reads_only_its_own_summary(): void
    {
        $this->store();
        $this->orm->getAdapter()->execute(
            'CREATE TABLE os_conversation_owner_summary (
                id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id TEXT NOT NULL,
                summary_text TEXT NOT NULL, active_intent TEXT NOT NULL,
                covered_through_id TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        );
        $this->orm->getAdapter()->execute(
            "INSERT INTO os_conversation_owner_summary VALUES ('7:default:anna', 'default', 'anna', 'anna plans a trip', 'trip', 't1', '2026-12-01 10:00:00')",
        );
        $summaries = (new ConversationSummaryStore())->withOrmManager($this->orm);

        $this->signIn('anna', UserRole::Editor);
        self::assertSame('anna plans a trip', $summaries->get()['summary']);
        $this->signIn('bohdan', UserRole::Member);
        self::assertSame('', $summaries->get()['summary']);
    }

    private function store(): ConversationStore
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE os_conversation_turn (
                id TEXT PRIMARY KEY,
                tenant_id TEXT,
                role TEXT NOT NULL,
                text TEXT NOT NULL,
                meta_json TEXT NOT NULL DEFAULT "[]",
                created_at TEXT NOT NULL,
                owner_id TEXT
            )',
        );

        return (new ConversationStore())->withOrmManager($this->orm);
    }

    private function legacyTurn(string $id, string $text): void
    {
        $this->turnOf($id, null, $text);
    }

    private function turnOf(string $id, ?string $owner, string $text, string $site = 'default'): void
    {
        $this->orm->getAdapter()->execute(
            "INSERT INTO os_conversation_turn (id, tenant_id, role, text, meta_json, created_at, owner_id) VALUES (:id, :site, 'user', :text, '[]', '2026-12-01 10:00:00', :owner)",
            ['id' => $id, 'site' => $site, 'text' => $text, 'owner' => $owner],
        );
    }

    private function signIn(string $id, UserRole $role, string $site = 'default'): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $site, role: $role)));
    }

    /**
     * @param list<array<string, mixed>> $turns
     * @return list<string>
     */
    private static function texts(array $turns): array
    {
        return array_map(static fn (array $t): string => (string) $t['text'], $turns);
    }
}
