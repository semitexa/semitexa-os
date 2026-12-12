<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\ApproveSkillHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ConversationClearHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ConversationHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\IntentHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ProactiveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SuggestionsHandler;
use Semitexa\Os\Application\Payload\Request\SuggestionsPayload;
use Semitexa\Os\Application\Service\OsAssistant;
use Semitexa\Os\Application\Service\Server\PlannerWarmupListener;
use Semitexa\Os\Application\Service\Server\WeaveTimerListener;

/**
 * SEMITEXA_OS_ASSISTANT: a shell usable by clicks alone, with nothing
 * reaching for a model when the assistant is off.
 */
final class OsAssistantSwitchTest extends TestCase
{
    private const NAMES = [OsAssistant::ENV, 'LLM_BACKEND', 'LLM_BASE_URL', 'LLM_REMOTE_OLLAMA_URL', 'GEMINI_API_KEY', 'ANTHROPIC_API_KEY'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name . '='); // set and empty: the .env file is not read underneath
        }
    }

    protected function tearDown(): void
    {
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
        foreach ([IntentHandler::class, ApproveSkillHandler::class, SuggestionsHandler::class, ProactiveHandler::class, ConversationHandler::class, ConversationClearHandler::class] as $class) {
            $body = self::methodBody($class, 'handle');
            self::assertMatchesRegularExpression('/^\s*OsAssistant::refuseWhenOff\(\'\/os\/[a-z\/]+\'\);/', $body, $class . ' must refuse first');
        }
    }

    #[Test]
    public function nothing_in_the_background_starts_with_the_assistant_off(): void
    {
        foreach ([PlannerWarmupListener::class => 'Timer::after', WeaveTimerListener::class => 'Timer::tick'] as $class => $start) {
            $body = self::methodBody($class, 'handle');
            $guard = strpos($body, '!OsAssistant::isOn()');
            self::assertNotFalse($guard, $class . ' no longer asks whether the assistant is on');
            self::assertLessThan((int) strpos($body, $start), $guard, $class . ' must ask before it starts its timer');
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
