<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveGraphHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveNodeAddHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveNodeRemoveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveNodeSaveHandler;
use Semitexa\Os\Application\Payload\Request\WeaveGraphPayload;
use Semitexa\Os\Application\Payload\Request\WeaveNodeAddPayload;
use Semitexa\Os\Application\Payload\Request\WeaveNodeRemovePayload;
use Semitexa\Os\Application\Payload\Request\WeaveNodeSavePayload;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Application\Service\OsGraph;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\WeaveShowSkill;
use Semitexa\Os\Application\Service\Weaver;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Prompt\Application\Service\PromptRegistry;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;
use Semitexa\Weave\Application\Service\GraphStore;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Exception\UnknownNodeException;
use Semitexa\Weave\Domain\Model\Node;

/**
 * What one person told the assistant, and what it noticed in their conversation, is read by nobody else of the same
 * site. The site's own map, which mirrors its content, stays everybody's.
 */
final class MemoryPerAccountTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private ?AuthenticatableInterface $userBefore = null;
    private ?AuthResult $resultBefore = null;

    private OrmManager $orm;

    /** @var \ArrayObject<string, mixed> "module/key" or "module/key@account" => value */
    private \ArrayObject $kept;

    /** @var list<LlmRequest> what the model was asked */
    private array $asked = [];

    /** The site of the request; '' where the installation has one only. */
    private string $site = '';

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        CoroutineLocal::remove('os.graph.briefing');
        foreach (['SEMITEXA_WINDOW_MODE' => 'web', 'SEMITEXA_OS_AUTH' => ''] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv("{$name}={$value}");
        }
        $this->kept = new \ArrayObject();
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE weave_node (id TEXT PRIMARY KEY, tenant_id TEXT, kind TEXT NOT NULL, title TEXT NOT NULL, title_key TEXT NOT NULL, token_key TEXT, ext_ref TEXT, properties_json TEXT NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\')',
            'CREATE UNIQUE INDEX uniq_weave_node_kind_title ON weave_node (tenant_id, owner_id, kind, title_key)',
            'CREATE TABLE weave_edge (id TEXT PRIMARY KEY, tenant_id TEXT, from_id TEXT NOT NULL, to_id TEXT NOT NULL, relation TEXT NOT NULL, weight INTEGER NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\')',
            'CREATE UNIQUE INDEX uniq_weave_edge_triple ON weave_edge (tenant_id, owner_id, from_id, to_id, relation)',
            'CREATE TABLE os_conversation_turn (id TEXT PRIMARY KEY, tenant_id TEXT, role TEXT NOT NULL, text TEXT NOT NULL, meta_json TEXT NOT NULL DEFAULT "[]", created_at TEXT NOT NULL, owner_id TEXT)',
        ] as $statement) {
            $this->orm->getAdapter()->execute($statement);
        }
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
        CoroutineLocal::remove('os.graph.briefing');
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->orm->shutdown();
    }

    #[Test]
    public function what_one_person_told_the_assistant_another_does_not_read_anywhere(): void
    {
        $this->signIn('anna', UserRole::Editor);
        $this->world()->remember('Clinic contract', 'project');
        $this->world()->attachPath('/srv/clients/clinic');
        $annas = $this->world()->mine()->search('Clinic contract')[0]->getId();
        self::assertStringContainsString('Clinic contract', $this->world()->recall());
        self::assertStringContainsString('Clinic contract', $this->world()->worldBriefing());

        // An admin of the site too: it is hers, not the site's.
        $this->signIn('bohdan', UserRole::Admin);
        self::assertSame("Your world is just getting started — nothing is connected to you yet. Tell me what you're working on.", $this->world()->recall());
        self::assertSame("I don't have anything about \"Clinic contract\" in your world yet.", $this->world()->recall('Clinic contract'));
        self::assertSame('', $this->world()->worldBriefing(), 'nor does his assistant carry it into a turn');
        self::assertSame([], $this->world()->projects());
        self::assertSame(['Bohdan'], array_column($this->drawn()['nodes'], 'label'));
        self::assertNull($this->drawn('Clinic contract')['focus']);
        $show = $this->createWithDependencies(WeaveShowSkill::class, ['graph' => $this->world()]);
        self::assertStringContainsString('don\'t have "Clinic contract"', $show->invoke(['query' => 'Clinic contract']));

        // Nor does he change it, knowing its id.
        self::assertSame(404, $this->save($annas, 'Taken over')->getStatusCode());
        self::assertSame(404, $this->remove($annas)->getStatusCode());
        $add = new WeaveNodeAddPayload();
        $add->setTitle('Under hers');
        $add->setParentId($annas);
        try {
            $this->createWithDependencies(WeaveNodeAddHandler::class, ['osGraph' => $this->world()])->handle($add, new ResourceResponse());
            self::fail('a node of hers is no parent of his');
        } catch (UnknownNodeException) {
        }

        // The same words of his are another thing.
        $his = $this->world()->remember('Clinic contract', 'project')['node'];
        self::assertNotSame($annas, $his->getId());
        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['Anna', 'Clinic contract', 'clinic'], $this->labels());
        self::assertSame('Clinic contract', $this->world()->mine()->node($annas)?->getTitle());
    }

    /** One pass of a timer, in one coroutine, builds a persona for two people. */
    #[Test]
    public function a_briefing_made_for_one_is_not_handed_to_the_next(): void
    {
        $this->signIn('anna', UserRole::Editor);
        $this->world()->remember('Clinic contract');
        $world = $this->world();
        self::assertStringContainsString('Clinic contract', $world->worldBriefing());

        $this->signIn('bohdan', UserRole::Editor);
        self::assertSame('', $world->worldBriefing());
    }

    /** What was remembered while the site had one memory goes where its conversation goes, and until then nobody reads it. */
    #[Test]
    public function what_was_remembered_before_goes_to_the_first_admin_and_is_hidden_from_others(): void
    {
        $this->beforeAccounts();

        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['Anna', 'Pricing'], $this->labels(), 'the site\'s own map is hers to see');
        self::assertSame([], $this->world()->mine()->search('Clinic contract'));
        $this->signIn('mark', UserRole::Member);
        self::assertSame('', $this->world()->worldBriefing());

        $this->signIn('olena', UserRole::Admin);
        self::assertSame(['Clinic contract', 'Olena', 'Pricing'], $this->labels());
        self::assertStringContainsString('Clinic contract', $this->world()->worldBriefing());

        $this->signIn('oksana', UserRole::Owner);
        self::assertSame(['Oksana', 'Pricing'], $this->labels(), 'hers, and not every admin\'s');
        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['Anna', 'Pricing'], $this->labels());
    }

    /** A desktop asks nobody at it to sign in, and everybody from another machine: its memory is not for the first admin among those. */
    #[Test]
    public function a_desktop_keeps_its_memory_from_whoever_signs_in_to_it_from_elsewhere(): void
    {
        putenv('SEMITEXA_WINDOW_MODE=os');
        $this->beforeAccounts();

        $this->signIn('olena', UserRole::Owner);
        self::assertSame(['Olena', 'Pricing'], $this->labels());
        self::assertSame('', $this->world()->worldBriefing());
        AuthContextStore::clear();
        self::assertStringContainsString('Clinic contract', $this->world()->worldBriefing());

        // The same machine with its sign-in turned on has nobody without an account any more.
        putenv('SEMITEXA_OS_AUTH=1');
        $this->signIn('olena', UserRole::Owner);
        self::assertSame(['Clinic contract', 'Olena', 'Pricing'], $this->labels());
    }

    /** The server's owner opens every site of it. What one of them remembered is for its own people. */
    #[Test]
    public function on_one_of_several_sites_it_waits_for_an_admin_of_that_site(): void
    {
        $this->beforeAccounts();
        $this->site = 'clinic';

        $this->signIn('oksana', UserRole::Owner, '');
        self::assertSame(['Oksana', 'Pricing'], $this->labels());

        $this->signIn('olena', UserRole::Admin, 'clinic');
        self::assertSame(['Clinic contract', 'Olena', 'Pricing'], $this->labels());
    }

    /** Taking it over is done by then: what went wrong after it is made good the next time, and not left for ever. */
    #[Test]
    public function two_graphs_of_one_person_that_could_not_be_joined_are_joined_the_next_time(): void
    {
        $this->beforeAccounts(self: 'Olena Koval');
        $hers = $this->world()->of('olena');
        $hers->addEdge($hers->upsertNode(NodeKind::Topic, 'Garden', [], OsGraph::FROM_WEAVER)->getId(), $this->world()->self($hers)->getId(), 'related_to');
        $this->orm->getAdapter()->execute("CREATE TRIGGER no_joining BEFORE DELETE ON weave_node BEGIN SELECT RAISE(ABORT, 'the database is away'); END");
        $this->signIn('olena', UserRole::Admin);
        $this->world()->mine();
        self::assertSame(2, $this->selves(), 'taken over, and not joined');
        // Somebody else who could have taken it asks in between.
        $this->signIn('oksana', UserRole::Owner);
        $this->world()->mine();

        $this->orm->getAdapter()->execute('DROP TRIGGER no_joining');
        $this->signIn('olena', UserRole::Admin);

        self::assertSame(['Clinic contract', 'Garden'], $this->around($this->world()->self()));
        self::assertSame(1, $this->selves());
    }

    /** The weaver runs on a timer: it may have begun Olena's graph before she opened anything. */
    #[Test]
    public function whoever_takes_the_old_memory_stays_one_person_in_it(): void
    {
        $this->beforeAccounts(self: 'Olena Koval');
        $hers = $this->world()->of('olena');
        $begun = $this->world()->self($hers);
        $hers->addEdge($hers->upsertNode(NodeKind::Topic, 'Garden', [], OsGraph::FROM_WEAVER)->getId(), $begun->getId(), 'related_to');

        $this->signIn('olena', UserRole::Admin);

        $self = $this->world()->self();
        self::assertSame(['Clinic contract', 'Garden'], $this->around($self));
        self::assertSame(1, $this->selves());
        self::assertSame('Gardener', $self->getProperties()['role'] ?? null, 'what she had told about herself is kept');
    }

    #[Test]
    public function the_site_s_own_map_is_read_and_added_to_and_changed_by_nobody_here(): void
    {
        $page = $this->store()->upsertNodeByRef(NodeKind::Topic, 'cms:page:1', 'Pricing', [], 'cms:map');
        $this->signIn('bohdan', UserRole::Owner);

        foreach ([$this->save($page->getId(), 'Free of charge'), $this->remove($page->getId())] as $refused) {
            self::assertSame(403, $refused->getStatusCode());
            self::assertStringContainsString('the site\'s own map', (string) $refused->getContent());
        }
        $add = new WeaveNodeAddPayload();
        $add->setTitle('Ask the accountant');
        $add->setParentId($page->getId());
        $this->createWithDependencies(WeaveNodeAddHandler::class, ['osGraph' => $this->world()])->handle($add, new ResourceResponse());

        self::assertSame(['Ask the accountant'], $this->around($page));
        self::assertSame(['Pricing'], array_keys(array_filter(array_column($this->drawn()['nodes'], 'site', 'label'))), 'the page is told which one has no form');
        $this->signIn('anna', UserRole::Editor);
        self::assertSame([], $this->around($page), 'his note on it is his');
        self::assertSame('Pricing', $this->store()->node($page->getId())?->getTitle());
    }

    #[Test]
    public function what_the_weaver_notices_goes_to_whoever_said_it(): void
    {
        $conversation = (new ConversationStore())->withOrmManager($this->orm);
        $this->signIn('anna', UserRole::Editor);
        $conversation->append(ConversationStore::ROLE_USER, 'The clinic wants its contract by Friday.');
        $this->world()->remember('Secret of Anna', 'project');
        usleep(1100);
        $this->signIn('bohdan', UserRole::Admin);
        $conversation->append(ConversationStore::ROLE_USER, 'Plan the garden.');
        AuthContextStore::clear();

        $model = $this->createStub(LlmProviderInterface::class);
        $model->method('healthCheck')->willReturn(true);
        $model->method('complete')->willReturnCallback(function (LlmRequest $request): LlmResponse {
            $this->asked[] = $request;
            $thing = str_contains($request->userMessage, 'clinic') ? 'Clinic contract' : 'Garden plan';

            return new LlmResponse('{"entities":[{"title":"' . $thing . '","kind":"project"}],"relations":[{"from":"self","to":"' . $thing . '","relation":"works_on"}]}', true);
        });
        $weaver = $this->createWithDependencies(Weaver::class, [
            'providers' => (new LlmProviderResolver())->withProvider($model), 'conversation' => $conversation,
            'settings' => $this->settings(), 'prompts' => new PromptRegistry(), 'osGraph' => $this->world(),
        ]);
        self::assertSame(['woven', 'woven'], [$weaver->weave(true)['status'], $weaver->weave(true)['status']]);

        self::assertCount(2, $this->asked);
        self::assertStringContainsString('Secret of Anna', $this->asked[0]->systemPrompt, 'her own things, so that one of them is not made twice');
        self::assertNotSame('', $this->asked[1]->systemPrompt);
        self::assertStringNotContainsString('Anna', $this->asked[1]->systemPrompt, 'his batch goes to the model without them');
        self::assertSame(0, $this->store()->counts()['nodes'], 'nothing of it is the site\'s');
        $this->signIn('anna', UserRole::Editor);
        self::assertSame(['Anna', 'Clinic contract', 'Secret of Anna'], $this->labels());
        $this->signIn('bohdan', UserRole::Admin);
        self::assertSame(['Bohdan', 'Garden plan'], $this->labels());
        self::assertSame(['Garden plan'], $this->around($this->world()->self()));
    }

    /** With no account there is one memory, the site's, as there is one conversation. */
    #[Test]
    public function a_desktop_without_accounts_keeps_the_one_memory_it_had(): void
    {
        $this->beforeAccounts();

        self::assertSame(['Clinic contract', 'Pricing', 'You'], $this->labels());
        $this->world()->remember('Garden');
        self::assertSame(4, $this->store()->counts()['nodes']);
        self::assertSame([], array_filter(array_column($this->drawn()['nodes'], 'site')), 'all of it is theirs');
    }

    /** A project may bind a store of its own. One that knows no accounts would give everybody the same memory. */
    #[Test]
    public function a_store_that_keeps_no_accounts_apart_is_not_used_for_one(): void
    {
        $world = $this->createWithDependencies(OsGraph::class, ['graph' => $this->createStub(GraphStoreInterface::class), 'settings' => $this->settings()]);
        $this->signIn('anna', UserRole::Editor);

        $this->expectException(\LogicException::class);
        $world->mine();
    }

    /** One memory for everybody, as a site had it: what its people told the assistant, beside a page of the site. */
    private function beforeAccounts(string $self = 'You'): void
    {
        AuthContextStore::clear();
        $me = $this->store()->upsertNode(NodeKind::Person, $self, ['is_self' => true, 'role' => 'Gardener'], 'os:self');
        $this->kept['os/graph.self_node_id'] = $me->getId();
        $contract = $this->world()->remember('Clinic contract')['node'];
        $page = $this->store()->upsertNodeByRef(NodeKind::Topic, 'cms:page:1', 'Pricing', [], 'cms:map');
        $this->store()->addEdge($contract->getId(), $page->getId(), 'about', 100, OsGraph::FROM_WEAVER);
    }

    private function signIn(string $id, UserRole $role, string $site = ''): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $site, role: $role)));
        $this->kept['os/user_name@' . $id] = ucfirst($id);
    }

    private function store(): GraphStore
    {
        return $this->createWithDependencies(GraphStore::class, ['orm' => $this->orm]);
    }

    /** As another worker has it: nothing is remembered between two calls but what is stored. */
    private function world(): OsGraph
    {
        $settings = $this->settings();

        return $this->createWithDependencies(OsGraph::class, [
            'graph' => $this->store(), 'settings' => $settings, 'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings]),
            'tenantContextStore' => $this->tenants(),
        ]);
    }

    private function tenants(): TenantContextStoreInterface
    {
        $site = new class ($this->site) implements TenantContextInterface {
            public function __construct(private string $id) {}
            public function getTenantId(): string { return $this->id === '' ? 'default' : $this->id; }
            public function isDefault(): bool { return $this->id === ''; }
            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
            public function hasLayer(TenantLayerInterface $layer): bool { return false; }
        };
        $tenants = $this->createStub(TenantContextStoreInterface::class);
        $tenants->method('tryGet')->willReturn($site);

        return $tenants;
    }

    private function settings(): SettingsStoreInterface
    {
        $settings = $this->createStub(SettingsStoreInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $module, string $key): mixed => $this->kept["{$module}/{$key}"] ?? null);
        $settings->method('getForUser')->willReturnCallback(fn (string $module, string $key, string $user): mixed => $this->kept["{$module}/{$key}@{$user}"] ?? null);
        $settings->method('set')->willReturnCallback(function (string $module, string $key, mixed $value): void {
            $this->kept["{$module}/{$key}"] = $value;
        });
        $settings->method('setForUser')->willReturnCallback(function (string $module, string $key, mixed $value, string $user): void {
            $this->kept["{$module}/{$key}@{$user}"] = $value;
        });
        $settings->method('claim')->willReturnCallback(function (string $module, string $key, mixed $expected, mixed $next): bool {
            $mine = ($this->kept["{$module}/{$key}"] ?? '') === $expected;
            $mine && $this->kept["{$module}/{$key}"] = $next;

            return $mine;
        });

        return $settings;
    }

    /** @return array{nodes: list<array<string, mixed>>, focus: ?array<string, mixed>} what the Workspace draws */
    private function drawn(string $query = ''): array
    {
        $payload = new WeaveGraphPayload();
        $payload->setFocusQuery($query);
        $told = json_decode((string) $this->createWithDependencies(WeaveGraphHandler::class, ['osGraph' => $this->world()])->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($told);

        return $told;
    }

    /** @return list<string> */
    private function labels(): array
    {
        $labels = array_column($this->drawn()['nodes'], 'label');
        sort($labels);

        return $labels;
    }

    /** How many of the people in their memory are they themselves. */
    private function selves(): int
    {
        return count(array_filter($this->world()->mine()->nodesByKind(NodeKind::Person), static fn (Node $node): bool => ($node->getProperties()['is_self'] ?? false) === true));
    }

    /** @return list<string> */
    private function around(Node $node): array
    {
        $titles = array_map(static fn (Node $next): string => $next->getTitle(), $this->world()->mine()->neighborhood($node->getId())['neighbors']);
        sort($titles);

        return $titles;
    }

    private function save(string $id, string $title): ResourceResponse
    {
        $payload = new WeaveNodeSavePayload();
        $payload->setId($id);
        $payload->setTitle($title);

        return $this->createWithDependencies(WeaveNodeSaveHandler::class, ['osGraph' => $this->world()])->handle($payload, new ResourceResponse());
    }

    private function remove(string $id): ResourceResponse
    {
        $payload = new WeaveNodeRemovePayload();
        $payload->setId($id);

        return $this->createWithDependencies(WeaveNodeRemoveHandler::class, ['osGraph' => $this->world()])->handle($payload, new ResourceResponse());
    }
}
