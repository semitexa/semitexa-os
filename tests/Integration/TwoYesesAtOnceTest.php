<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Integration;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;

/**
 * Two tabs say yes to one question side by side: the first is written and not committed yet when the second comes. It
 * waits for it, and then finds the question answered. On two connections, each of a pool of its own.
 */
#[RequiresPhpExtension('swoole')]
final class TwoYesesAtOnceTest extends TestCase
{
    #[Test]
    public function the_second_one_runs_nothing(): void
    {
        /** @var \ArrayObject<string, mixed> $came */
        $came = new \ArrayObject();
        $failure = null;
        $hooks = Runtime::getHookFlags();
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            Coroutine\run(static function () use ($came, &$failure): void {
                [$orm, $other] = [new OrmManager(), new OrmManager(connectionName: 'second-tab')];
                $who = 'asked-' . bin2hex(random_bytes(6));
                $question = ['skill' => 'sell', 'arguments' => ['price' => '1']];
                self::signIn($who);
                try {
                    [$store, $tab] = [(new ConversationStore())->withOrmManager($orm), (new ConversationStore())->withOrmManager($other)];
                    $store->append(ConversationStore::ROLE_ASSISTANT, 'May I?', ['ref' => 'm-1', 'decision' => 'needs_confirmation', 'question' => $question]);
                    self::assertCount(1, $tab->turns(), 'its connection is open');
                    $second = new Channel(1);
                    $orm->getTransactionManager()->run(static function () use ($store, $tab, $question, $who, $second, $came): void {
                        $store->answer('m-1', 'y-1', [$question]);
                        Coroutine::create(static function () use ($tab, $question, $who, $second): void {
                            self::signIn($who);
                            try {
                                $tab->answer('m-1', 'y-2', [$question]);
                                $second->push('it was taken');
                            } catch (\Throwable $e) {
                                $second->push($e);
                            }
                        });
                        Coroutine::sleep(0.2);
                        $came['waits'] = $second->isEmpty();
                    });
                    $came['second'] = $second->pop(10);
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $orm->getQueryAdapter()->execute('DELETE FROM `os_conversation_turn` WHERE `owner_id` = :who', ['who' => $who]);
                    $orm->shutdown();
                    $other->shutdown();
                }
            });
        } finally {
            // Hooks left on outside a coroutine break PDO in later tests.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }
        if ($failure !== null) {
            throw $failure;
        }

        self::assertTrue($came['waits'] ?? null, 'for the row');
        $second = $came['second'] ?? null;
        self::assertInstanceOf(QuestionAnsweredException::class, $second);
        self::assertSame('y-1', $second->yes);
    }

    private static function signIn(string $id): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: 'default', role: UserRole::Member)));
    }
}
