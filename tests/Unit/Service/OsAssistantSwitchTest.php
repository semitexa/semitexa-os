<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\ApproveSkillHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ConversationClearHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ConversationHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\IntentHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PipelineHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ProactiveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SuggestionsHandler;
use Semitexa\Os\Application\Payload\Request\SuggestionsPayload;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\OsAssistant;
use Semitexa\Os\Application\Service\Server\PlannerWarmupListener;
use Semitexa\Os\Application\Service\Server\WeaveTimerListener;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;

/**
 * SEMITEXA_OS_ASSISTANT: a shell usable by clicks alone, with nothing
 * reaching for a model when the assistant is off.
 */
final class OsAssistantSwitchTest extends TestCase
{
    use HasModelConnections;

    private const NAMES = [OsAssistant::ENV, 'LLM_BACKEND', 'LLM_BASE_URL', 'LLM_REMOTE_OLLAMA_URL', 'GEMINI_API_KEY', 'ANTHROPIC_API_KEY'];

    /** @var array<string, string|false> */
    private array $saved = [];

    private mixed $connectionsBefore = null;

    protected function setUp(): void
    {
        // The worker's own store of connections, over an empty table of this test's.
        $this->emptyDatabase();
        $this->worker();
        $kept = new \ReflectionProperty(OsAssistant::class, 'connections');
        $this->connectionsBefore = $kept->getValue();
        $kept->setValue(null, $this->stored);
        foreach (self::NAMES as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name . '='); // set and empty: the .env file is not read underneath
        }
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(OsAssistant::class, 'connections'))->setValue(null, $this->connectionsBefore);
        $this->restoreEnvironment();
        $this->orm->shutdown();
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    #[Test]
    public function the_assistant_is_on_unless_the_setting_says_otherwise(): void
    {
        self::assertTrue(OsAssistant::isOn(), 'an empty setting keeps the assistant, as before');
        putenv(OsAssistant::ENV . '=on');
        self::assertTrue(OsAssistant::isOn());
        putenv(OsAssistant::ENV . '=OFF');
        self::assertFalse(OsAssistant::isOn());
    }

    #[Test]
    public function auto_is_on_only_when_a_provider_is_configured(): void
    {
        putenv(OsAssistant::ENV . '=auto');
        self::assertFalse(OsAssistant::isOn(), 'no provider setting: no assistant');
        putenv('GEMINI_API_KEY=k');
        self::assertTrue(OsAssistant::isOn());
        putenv('GEMINI_API_KEY=');
        putenv('LLM_BACKEND=local');
        self::assertTrue(OsAssistant::isOn());
    }

    #[Test]
    public function auto_counts_a_stored_connection_of_the_platforms(): void
    {
        putenv(OsAssistant::ENV . '=auto');
        $this->stored->add(new ModelConnection('01a2b000-0000-7000-8000-000000000001', 'site-a', 'Its own', 'gemini', '', ['one']));
        self::assertFalse(OsAssistant::isOn(), 'what one site connected is not everybody\'s');
        $this->stored->add($main = new ModelConnection('01a2b000-0000-7000-8000-000000000002', ModelConnections::PLATFORM, 'Main', 'gemini', '', ['one']));
        self::assertTrue(OsAssistant::isOn(), 'without a restart');
        putenv(OsAssistant::ENV . '=off');
        self::assertFalse(OsAssistant::isOn());

        putenv(OsAssistant::ENV . '=auto');
        $this->stored->remove($main);
        self::assertFalse(OsAssistant::isOn());
        $this->stored->add($main);
        $this->orm->getAdapter()->execute('ALTER TABLE os_model_connection RENAME COLUMN tenant_id TO another');
        self::assertFalse(OsAssistant::isOn(), 'a table that cannot be read does not take the desktop down');
    }

    /** Nobody gives a static question its store: the one it makes itself reads the database of the settings. */
    #[Test]
    public function auto_asks_the_database_that_the_settings_name(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'os');
        $there = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: $file));
        $kept = new \ReflectionProperty(OsAssistant::class, 'connections');
        try {
            $there->getAdapter()->execute(self::TABLE);
            putenv(OsAssistant::ENV . '=auto');
            $this->set('DB_DRIVER', 'sqlite');
            $this->set('DB_SQLITE_PATH', $file);
            $this->set('DB_SQLITE_MEMORY', '');
            $kept->setValue(null, null);
            self::assertFalse(OsAssistant::isOn());

            (new ModelConnections())->withOrmManager($there)->add(new ModelConnection('01a2b000-0000-7000-8000-000000000003', ModelConnections::PLATFORM, 'There', 'gemini', '', ['one']));
            $kept->setValue(null, null); // what was read is kept for two seconds
            self::assertTrue(OsAssistant::isOn());
        } finally {
            $kept->setValue(null, null);
            $there->shutdown();
            unlink($file);
        }
    }

    #[Test]
    public function an_assistant_route_does_not_exist_with_the_assistant_off(): void
    {
        putenv(OsAssistant::ENV . '=off');
        $handler = (new \ReflectionClass(SuggestionsHandler::class))->newInstanceWithoutConstructor();

        $this->expectException(NotFoundException::class);
        $handler->handle(new SuggestionsPayload(), new ResourceResponse());
    }

    #[Test]
    public function every_assistant_route_refuses_before_it_does_anything(): void
    {
        foreach ([IntentHandler::class, ApproveSkillHandler::class, PipelineHandler::class, SuggestionsHandler::class, ProactiveHandler::class, ConversationHandler::class, ConversationClearHandler::class] as $class) {
            $body = self::methodBody($class, 'handle');
            self::assertMatchesRegularExpression('/^\s*OsAssistant::refuseWhenOff\(\'\/os\/[a-z\/]+\'\);/', $body, $class . ' must refuse first');
        }
    }

    #[Test]
    public function nothing_in_the_background_starts_with_the_assistant_off(): void
    {
        foreach ([
            PlannerWarmupListener::class => ['Timer::after', '/if \(OsAssistant::isOn\(\)\) \{\s+\$loop->warmPlanner\(\);\s+\}/'],
            WeaveTimerListener::class => ['Timer::tick', '/if \(!OsAssistant::isOn\(\)\) \{\s+return;[^\n]*\s+\}(?:\s+\/\/[^\n]*)*\s+\$tenants->eachTenant\(/'],
        ] as $class => [$start, $asks]) {
            $body = self::methodBody($class, 'handle');
            $guard = strpos($body, 'OsAssistant::isOff()');
            self::assertNotFalse($guard, $class . ' no longer asks whether the assistant is off');
            self::assertLessThan((int) strpos($body, $start), $guard, $class . ' must ask before it starts its timer');
            self::assertMatchesRegularExpression($asks, substr($body, (int) strpos($body, $start)), $class . ' must ask when its time comes: a model may be connected while the server runs');
        }
    }

    /** @param class-string $class */
    private static function methodBody(string $class, string $method): string
    {
        $m = new \ReflectionMethod($class, $method);
        $lines = file((string) $m->getFileName());
        self::assertIsArray($lines);
        $source = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        return substr($source, (int) strpos($source, '{') + 1);
    }
}
