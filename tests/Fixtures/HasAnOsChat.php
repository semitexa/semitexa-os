<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Fixtures;

use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ConversationMemory;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Application\Service\ConversationSummaryStore;
use Semitexa\Os\Application\Service\OsSessionStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * What a SkillLoopRunner answers into: a conversation kept in memory, a session log that keeps nothing, and a
 * model. Every ending of a turn is written there, a refused approval too, so a runner cannot do without them.
 */
trait HasAnOsChat
{
    use BuildsContainerManagedObjects;

    private ConversationStore $conversation;

    private ConversationSummaryStore $summaries;

    private OrmManager $chatOrm;

    /** @return array<string, object> the runner's properties, for createWithDependencies() */
    private function osChat(?LlmProviderInterface $model = null): array
    {
        $this->chatOrm = $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute('CREATE TABLE os_conversation_turn (id TEXT PRIMARY KEY, tenant_id TEXT, role TEXT NOT NULL, text TEXT NOT NULL, meta_json TEXT NOT NULL DEFAULT "[]", created_at TEXT NOT NULL, owner_id TEXT)');
        $orm->getAdapter()->execute('CREATE TABLE os_conversation_owner_summary (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id TEXT NOT NULL, summary_text TEXT NOT NULL, active_intent TEXT NOT NULL, covered_through_id TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $this->conversation = (new ConversationStore())->withOrmManager($orm);
        $this->summaries = (new ConversationSummaryStore())->withOrmManager($orm);

        return [
            'providers' => (new LlmProviderResolver())->withProvider($model ?? $this->createStub(LlmProviderInterface::class)),
            'session' => $this->createWithDependencies(OsSessionStore::class, ['settings' => $this->createStub(SettingsStoreInterface::class)]),
            'conversation' => $this->conversation,
            'memory' => $this->createWithDependencies(ConversationMemory::class, ['conversation' => $this->conversation, 'summaries' => $this->summaries]),
        ];
    }

    /**
     * What was said before, the person first and each turn a millisecond after the one before it.
     *
     * @param list<string> $texts
     */
    private function saidBefore(array $texts): void
    {
        foreach ($texts as $i => $text) {
            $this->conversation->append($i % 2 === 0 ? ConversationStore::ROLE_USER : ConversationStore::ROLE_ASSISTANT, $text);
            usleep(1100);
        }
    }

    /** @return list<string> "<role>: <text>", oldest first */
    private function said(): array
    {
        return array_map(static fn (array $turn): string => $turn['role'] . ': ' . $turn['text'], $this->conversation->turns());
    }
}
