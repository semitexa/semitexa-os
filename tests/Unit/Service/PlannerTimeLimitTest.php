<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;

/** How long the planner waits for a model of one's own: the first call there pays for the whole prompt. */
final class PlannerTimeLimitTest extends TestCase
{
    use HasModelConnections;

    protected function setUp(): void
    {
        $this->set('LLM_BACKEND', 'gemini');
        $this->emptyDatabase();
        $this->worker();
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        $this->restoreEnvironment();
    }

    /** The owner puts another connection to use while the workers run: what the last one has read is not read there. */
    #[Test]
    public function another_runtime_and_another_model_get_the_long_limit_once_more(): void
    {
        $runner = $this->createWithDependencies(SkillLoopRunner::class, ['providers' => $this->models]);
        $this->http->queue(HttpResponse::make(400, '{}'), ...array_fill(0, 6, HttpResponse::make(200, '{"message":{"content":"hi"}}')));
        $said = [];
        foreach ([['first', 'small'], ['first', 'small'], ['first', 'small'], ['second', 'small'], ['second', 'small'], ['second', 'large'], ['first', 'small']] as $i => [$host, $model]) {
            $this->stored->add(new ModelConnection('01a2b000-0000-7000-8000-00000000000' . $i, ModelConnections::PLATFORM, 'Main', 'remote_ollama', "http://{$host}:11434", [$model], chosenAt: $i + 1));
            /** @var LlmResponse $answer */
            $answer = (new \ReflectionMethod($runner, 'completePlanner'))->invoke($runner, new LlmRequest('system', 'hello'));
            $said[] = $answer->success;
        }

        // One that has not answered yet is a cold one still.
        self::assertSame([false, true, true, true, true, true, true], $said);
        self::assertSame(
            [300.0, 300.0, 160.0, 300.0, 160.0, 300.0, 160.0],
            array_map(static fn (HttpCallOptions $options): float => $options->timeout, $this->http->recordedOptions()),
        );
    }

    /** The reserve answered, and the runtime that is asked first was cut off in the middle of its first reading (review, os#102). */
    #[Test]
    public function an_answer_of_a_reserve_leaves_the_first_one_its_long_limit(): void
    {
        $this->set('LLM_FALLBACK', 'gemini');
        $this->stored->add(new ModelConnection('01a2b000-0000-7000-8000-000000000001', ModelConnections::PLATFORM, 'Main', 'remote_ollama', 'http://first:11434', ['small'], chosenAt: 1));
        $runner = $this->createWithDependencies(SkillLoopRunner::class, ['providers' => $this->models]);
        $own = HttpResponse::make(200, '{"message":{"content":"hi"}}');
        $this->http->queue(HttpResponse::make(400, '{}'), HttpResponse::make(200, '{"candidates":[{"content":{"parts":[{"text":"hi"}]}}]}'), $own, $own);
        $by = [];
        for ($i = 0; $i < 3; $i++) {
            /** @var LlmResponse $answer */
            $answer = (new \ReflectionMethod($runner, 'completePlanner'))->invoke($runner, new LlmRequest('system', 'hello'));
            $by[] = $answer->servedBy;
        }

        self::assertSame(['gemini:model-of-settings', 'remote_ollama:small', 'remote_ollama:small'], $by);
        self::assertSame(
            [300.0, 300.0, 300.0, 160.0],
            array_map(static fn (HttpCallOptions $options): float => $options->timeout, $this->http->recordedOptions()),
        );
    }
}
