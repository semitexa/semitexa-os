<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\PlannerResponse;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Service\ModelAtHand;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;

/** What the chat says when its model cannot be asked or fails: "try again in a minute" only when a minute can help. */
final class ModelAtHandTest extends TestCase
{
    use HasModelConnections;

    private const string KEY_REFUSED = 'The AI provider does not accept the key it is given. The server’s owner can change it in AI providers.';
    private const string NOT_SET_UP = 'No language model answers with these settings: there is no key, or the provider does not know the model. The server’s owner can connect one in AI providers.';
    private const string UNREACHABLE = 'I cannot reach my language model right now. Please try again in a minute.';
    private const string USED_UP = 'The account at the AI provider is used up: no credit is left, or no more is allowed for today. The server’s owner can add some there or use another connection in AI providers.';
    private const string NO_ANSWER = 'My language model gave no answer to this. Try to say it in other words.';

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

    /** @return iterable<string, array{HttpResponse|HttpTransportException, ?string, ?string}> what its provider answers, what the chat says, why it is not there */
    public static function answers(): iterable
    {
        yield 'it is there' => [HttpResponse::make(200, '{"name":"models/one"}'), null, null];
        yield 'the key is refused' => [HttpResponse::make(401, '{}'), self::KEY_REFUSED, 'unauthorized'];
        yield 'the model is unknown' => [HttpResponse::make(404, '{}'), self::NOT_SET_UP, 'unconfigured'];
        yield 'it has trouble' => [HttpResponse::make(503, '{}'), self::UNREACHABLE, 'server_error'];
        yield 'nothing answers' => [new HttpTransportException(HttpTransportKind::Timeout, 'GET', 'https://gemini.settings.test/models/one', 'timed out'), self::UNREACHABLE, 'timeout'];
    }

    #[Test]
    #[DataProvider('answers')]
    public function the_chat_says_why_its_model_cannot_be_asked(HttpResponse|HttpTransportException $answer, ?string $said, ?string $why): void
    {
        $this->http->queue($answer);

        $outcome = null;
        $written = $this->written(function () use (&$outcome): void {
            $outcome = ModelAtHand::otherwise($this->models->provider(), 'hello');
        });

        // The address is told to the log alone: a site's admin talks to the platform's model, and need not know where it is.
        self::assertSame($why === null ? 0 : 1, substr_count($written, "[Semitexa] The language model cannot be asked why={$why} provider=gemini model=model-of-settings address=https://gemini.settings.test"), $written);
        self::assertSame($why === null ? null : [
            'hello', IntentDecision::Error, $said, 'The language model cannot be asked: ' . $why, 'gemini', 'model-of-settings',
        ], $outcome === null ? null : [
            $outcome->intent, $outcome->decision, $outcome->message, $outcome->error, $outcome->providerName, $outcome->providerModel,
        ]);
    }

    /** @return iterable<string, array{?LlmFailure, string}> how a call failed, what the chat says */
    public static function failures(): iterable
    {
        yield 'the key is refused' => [LlmFailure::Unauthorized, self::KEY_REFUSED];
        yield 'the model is unknown' => [LlmFailure::Unconfigured, self::NOT_SET_UP];
        yield 'no credit' => [LlmFailure::NoCredit, self::USED_UP];
        yield 'the quota of the day' => [LlmFailure::QuotaExhausted, self::USED_UP];
        yield 'the model declined' => [LlmFailure::Refused, self::NO_ANSWER];
        yield 'the request was refused' => [LlmFailure::BadRequest, self::NO_ANSWER];
        yield 'nothing usable in it' => [LlmFailure::Malformed, self::NO_ANSWER];
        yield 'asked too often' => [LlmFailure::RateLimited, self::UNREACHABLE];
        yield 'it has trouble' => [LlmFailure::ServerError, self::UNREACHABLE];
        yield 'too slow' => [LlmFailure::Timeout, self::UNREACHABLE];
        yield 'nothing answers' => [LlmFailure::Network, self::UNREACHABLE];
        yield 'a provider that does not say' => [null, self::UNREACHABLE];
    }

    /** A provider may quote a part of the key, and name addresses: what it wrote is for the log. */
    #[Test]
    #[DataProvider('failures')]
    public function a_call_that_failed_is_worded_by_its_kind(?LlmFailure $why, string $said): void
    {
        $answer = null;
        $written = $this->written(function () use ($why, &$answer): void {
            $answer = ModelAtHand::failed($this->models->provider(), new LlmResponse(content: '', success: false, error: 'what the provider wrote', failure: $why));
        });

        $named = $why === null ? 'unknown' : $why->value;
        self::assertSame(1, substr_count($written, "[Semitexa] The language model gave no answer why={$named} provider=gemini model=model-of-settings address=https://gemini.settings.test error=what the provider wrote"), $written);
        self::assertEquals(new PlannerResponse(type: PlannerResponseType::Refuse, reason: 'The language model gave no answer.', message: $said), $answer);
    }

    /** The log names the first choice and its address; with the error of a reserve beside it somebody would mend the wrong key. */
    #[Test]
    public function a_reserve_that_failed_is_named_in_the_log(): void
    {
        $written = $this->written(function (): void {
            ModelAtHand::failed($this->models->provider(), new LlmResponse(content: '', success: false, error: 'what the reserve wrote', failure: LlmFailure::Unauthorized, servedBy: 'anthropic:claude-haiku-5-5'));
        });

        self::assertSame(1, substr_count($written, 'provider=gemini model=model-of-settings address=https://gemini.settings.test asked=anthropic:claude-haiku-5-5 error=what the reserve wrote'), $written);
    }

    /** With reserves behind it (LLM_FALLBACK, LLM_ROUTE_CHAT) a chat goes on while one of them can be asked. */
    #[Test]
    public function a_reserve_answers_for_the_first_choice_and_the_first_choice_says_why_nobody_does(): void
    {
        $this->set('LLM_FALLBACK', 'anthropic');
        $this->http->queue(HttpResponse::make(401, '{}'), HttpResponse::make(200, '{"id":"model-of-settings"}'));
        self::assertNull(ModelAtHand::otherwise($this->models->route('chat'), 'hello'));

        $this->http->queue(HttpResponse::make(401, '{}'), HttpResponse::make(503, '{}'));
        $silent = null;
        $this->written(function () use (&$silent): void {
            $silent = ModelAtHand::otherwise($this->models->route('chat'), 'hello');
        });
        self::assertInstanceOf(IntentOutcome::class, $silent);
        self::assertSame([self::KEY_REFUSED, 'gemini'], [$silent->message, $silent->providerName]);
    }

    #[Test]
    public function what_a_model_can_do_goes_by_the_first_choice_and_its_limits_reach_the_reserves(): void
    {
        $alone = $this->models->route('chat');
        $this->set('LLM_FALLBACK', 'anthropic');
        $withClaude = $this->models->route('chat');
        $this->set('LLM_FALLBACK', 'remote_ollama');
        $withOllama = $this->models->route('chat');
        $this->set('LLM_FALLBACK', '');
        $this->set('LLM_BACKEND', 'anthropic');
        $claude = $this->models->route('chat');

        self::assertSame(['gemini', 'gemini', 'gemini', 'anthropic'], array_map(static fn (LlmProviderInterface $model): string => ModelAtHand::first($model)->name(), [$alone, $withClaude, $withOllama, $claude]));
        // Ollama takes no tools: it would never be asked for a turn that offers some.
        self::assertSame([true, true, false, false], array_map(ModelAtHand::takesSkills(...), [$alone, $withClaude, $withOllama, $claude]));

        $this->http->queue(HttpResponse::make(503, '{}'), $hi = HttpResponse::make(200, '{"content":[{"type":"text","text":"hi"}],"stop_reason":"end_turn"}'), $hi);
        ModelAtHand::limited($withClaude, 7, 0, 99)->complete(new LlmRequest('', 'hello'));
        ModelAtHand::limited($claude, 7, 0, 99)->complete(new LlmRequest('', 'hello'));
        /** @var list<array{generationConfig?: array{maxOutputTokens?: int}, max_tokens?: int}> $sent */
        $sent = array_map(static fn (HttpRequest $request): mixed => json_decode((string) $request->body, true), $this->http->recorded());
        self::assertSame([99, 99, 2000], [$sent[0]['generationConfig']['maxOutputTokens'] ?? null, $sent[1]['max_tokens'] ?? null, $sent[2]['max_tokens'] ?? null], 'Claude alone keeps its own');
    }

    #[Test]
    public function an_answer_of_the_first_choice_is_told_from_one_of_a_reserve(): void
    {
        $alone = $this->models->route('chat');
        $this->set('LLM_FALLBACK', 'anthropic');
        $two = $this->models->route('chat');
        $this->set('LLM_FALLBACK', 'gemini:another');
        $ofOneProvider = $this->models->route('chat');
        [$hi, $no] = [HttpResponse::make(200, '{"candidates":[{"content":{"parts":[{"text":"hi"}]}}]}'), HttpResponse::make(400, '{}')];
        $this->http->queue($hi, $hi, $no, HttpResponse::make(200, '{"content":[{"type":"text","text":"hi"}],"stop_reason":"end_turn"}'), $no, $hi);
        $whose = [];
        foreach ([$alone, $two, $two, $ofOneProvider] as $model) {
            $answer = $model->complete(new LlmRequest('', 'hello'));
            $whose[] = [$answer->servedBy, $answer->success, ModelAtHand::firstAnswered($model, $answer)];
        }

        self::assertSame([[null, true, true], ['gemini:model-of-settings', true, true], ['anthropic:model-of-settings', true, false], ['gemini:another', true, false]], $whose);
    }

    /** One that knows no connections says yes or no, and no more. */
    #[Test]
    public function a_provider_of_an_application_is_asked_as_before(): void
    {
        $there = $this->createStub(LlmProviderInterface::class);
        $there->method('healthCheck')->willReturn(true);
        $gone = $this->createStub(LlmProviderInterface::class);
        $gone->method('healthCheck')->willReturn(false);

        self::assertNull(ModelAtHand::otherwise($there, 'hello'));
        self::assertSame(self::UNREACHABLE, ModelAtHand::otherwise($gone, 'hello')?->message);
    }
}
