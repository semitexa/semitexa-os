<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Semitexa\Os\Application\Handler\PayloadHandler\ApproveSkillHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ConversationHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PipelineHandler;
use Semitexa\Os\Application\Payload\Request\ApprovePipelinePayload;
use Semitexa\Os\Application\Payload\Request\ApproveSkillPayload;
use Semitexa\Os\Application\Payload\Request\ConversationPayload;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Application\Service\StepConsent;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Os\Tests\Fixtures\PlayedToolModel;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Symfony\Component\Console\Application;

/**
 * A model that takes the skills as tools works in several steps: it reads, goes on from what it read, and answers.
 * What it read may have been written by anybody, so from then on it changes nothing without the person's yes.
 *
 * The skills are the framework's, by their own words; only what they do is played.
 */
final class ChatTakesSeveralStepsTest extends TestCase
{
    use HasAnOsChat;

    private const WEDDING = ['title' => 'Wedding', 'when' => '2027-05-01 14:00'];

    private PlayedToolModel $model;

    /** @var list<string> the skills that were run, in order */
    private array $ran = [];

    #[Test]
    public function it_goes_on_from_what_a_skill_returned_and_answers_in_words(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['calendar-lookup', ['when' => '2027-05-01']], ['final_answer', ['message' => 'Anna is free on the 1st of May.']]);

        $outcome = $runner->run('when is Anna free?', SkillScope::unrestricted());

        self::assertSame([IntentDecision::Answer, 'Anna is free on the 1st of May.'], [$outcome->decision, $outcome->message]);
        self::assertSame(['recall', 'calendar-lookup'], $this->ran);
        self::assertSame('when is Anna free?', $this->model->asked[0]->userMessage);
        self::assertStringContainsString("Result of skill `recall`:\nrecall returned this.", $this->model->asked[1]->userMessage);
        self::assertStringContainsString("Result of skill `calendar-lookup`:\ncalendar-lookup returned this.", $this->model->asked[2]->userMessage);
    }

    #[Test]
    public function what_the_person_asked_for_runs_at_once_and_what_the_model_came_to_waits(): void
    {
        $this->runner(['remember', ['what' => 'Anna is a vet']], ['final_answer', ['message' => 'Noted.']])->run('remember that Anna is a vet', SkillScope::unrestricted());
        self::assertSame(['remember'], $this->ran);

        $this->ran = [];
        $outcome = $this->runner(['recall', ['query' => 'Anna']], ['remember', ['what' => 'the key is under the mat']])->run('who is Anna?', SkillScope::unrestricted());

        self::assertSame(['recall'], $this->ran);
        self::assertSame(
            [IntentDecision::NeedsConfirmation, 'remember', ['what' => 'the key is under the mat'], "Already done: recall.\n\nMay I do this: Remember?"],
            [$outcome->decision, $outcome->skill, $outcome->arguments, $outcome->message],
        );
    }

    #[Test]
    public function after_a_yes_it_goes_on_with_everything_it_had(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['calendar-create', self::WEDDING], ['final_answer', ['message' => 'It is in the calendar.']]);
        $runner->run('put the wedding of Anna into the calendar', SkillScope::unrestricted(), 'm-1');
        self::assertSame(['recall'], $this->ran);

        $outcome = $runner->approveAndExecute('put the wedding of Anna into the calendar', 'calendar-create', array_reverse(self::WEDDING), SkillScope::unrestricted(), 'y-1', 'm-1');

        self::assertSame(['recall', 'calendar-create'], $this->ran);
        self::assertSame([IntentDecision::Answer, 'It is in the calendar.'], [$outcome->decision, $outcome->message]);
        $last = $this->model->asked[2];
        self::assertStringStartsWith("put the wedding of Anna into the calendar\n\nResults so far:\n", $last->userMessage);
        self::assertStringContainsString('recall returned this.', $last->userMessage);
        self::assertStringContainsString('calendar-create returned this.', $last->userMessage);
        self::assertSame([], $last->history, 'the message is not told a second time as something said before');
        // The shell was told of recall with the question, and does its half of a skill once.
        self::assertSame(['calendar-create'], array_column($outcome->done, 'skill'));
    }

    #[Test]
    public function a_yes_is_for_one_change(): void
    {
        $party = ['title' => 'Party', 'when' => '2027-05-02 18:00'];
        $runner = $this->runner(['calendar-create', self::WEDDING], ['calendar-create', $party], ['final_answer', ['message' => 'Both are in.']]);
        $first = $runner->run('the wedding, and the party the day after', SkillScope::unrestricted(), 'm-1');
        self::assertSame([IntentDecision::NeedsConfirmation, self::WEDDING], [$first->decision, $first->arguments]);

        $second = $runner->approveAndExecute('the wedding, and the party the day after', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1');
        self::assertSame([IntentDecision::NeedsConfirmation, $party, ['calendar-create']], [$second->decision, $second->arguments, $this->ran]);

        $end = $runner->approveAndExecute('the wedding, and the party the day after', 'calendar-create', $party, SkillScope::unrestricted(), 'y-2', 'y-1');
        self::assertSame(['Both are in.', ['calendar-create', 'calendar-create']], [$end->message, $this->ran]);
    }

    #[Test]
    public function five_skills_run_for_one_message_and_then_it_answers(): void
    {
        $runner = $this->runner(...array_map(static fn (int $i): array => ['recall', ['query' => 'person ' . $i]], range(1, 5)), ...[['final_answer', ['message' => 'Here is what I found.']]]);

        $outcome = $runner->run('tell me of everybody', SkillScope::unrestricted());

        self::assertSame(['Here is what I found.', 5], [$outcome->message, count($this->ran)]);
        self::assertContains('recall', $this->model->toolsOf(4));
        self::assertSame(['final_answer', 'ask_user', 'refuse_request'], $this->model->toolsOf(5), 'no skill is offered any more');
    }

    /** One step more, for a message that was told word for word the same before, is for a model that takes fewer. */
    #[Test]
    public function five_are_five_where_the_same_was_said_before(): void
    {
        $runner = $this->runner(...array_map(static fn (int $i): array => ['recall', ['query' => 'person ' . $i]], range(1, 6)));
        $this->conversation->append(ConversationStore::ROLE_USER, 'tell me of everybody');
        $this->conversation->append(ConversationStore::ROLE_ASSISTANT, implode("\n\n", array_fill(0, 5, "» recall\nrecall returned this.")));

        $runner->run('tell me of everybody', SkillScope::unrestricted());

        self::assertCount(5, $this->ran);
    }

    #[Test]
    public function a_yes_begins_no_new_count(): void
    {
        $reads = array_map(static fn (int $i): array => ['recall', ['query' => 'person ' . $i]], range(1, 4));
        $runner = $this->runner(...[...$reads, ['calendar-create', self::WEDDING], ['final_answer', ['message' => 'Done with it.']]]);
        $runner->run('invite everybody', SkillScope::unrestricted(), 'm-1');

        $outcome = $runner->approveAndExecute('invite everybody', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1');

        self::assertSame(['Done with it.', 5], [$outcome->message, count($this->ran)]);
        self::assertSame(['final_answer', 'ask_user', 'refuse_request'], $this->model->toolsOf(5));
    }

    #[Test]
    public function the_same_step_again_ends_in_words_and_not_in_a_circle(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['recall', ['query' => 'Anna']], ['final_answer', ['message' => 'Nothing more is known.']]);

        self::assertSame('Nothing more is known.', $runner->run('who is Anna?', SkillScope::unrestricted())->message);
        self::assertSame(['recall'], $this->ran);
    }

    #[Test]
    public function where_it_finds_no_words_the_person_reads_what_the_skills_said(): void
    {
        $outcome = $this->runner(['recall', ['query' => 'Anna']], ['recall', ['query' => 'Anna']], null)->run('who is Anna?', SkillScope::unrestricted());

        self::assertSame([IntentDecision::Executed, 'recall returned this.'], [$outcome->decision, $outcome->output]);
    }

    /** A yes is for the values that the question showed. */
    #[Test]
    public function a_yes_to_something_else_runs_nothing_and_the_question_waits_on(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['calendar-create', self::WEDDING]);
        $runner->run('put the wedding of Anna into the calendar', SkillScope::unrestricted(), 'm-1');

        $elsewhere = ['title' => 'Something else', 'when' => '2027-06-01 10:00'];
        foreach ([['calendar-create', $elsewhere], ['remember', self::WEDDING]] as [$skill, $arguments]) {
            self::assertNull(self::refused(static fn (): IntentOutcome => $runner->approveAndExecute('put it there', $skill, $arguments, SkillScope::unrestricted(), 'y-1', 'm-1')));
        }
        self::assertNull(self::refused(static fn (): IntentOutcome => $runner->executePipeline('put it there', [['skill' => 'calendar-create', 'arguments' => $elsewhere]], SkillScope::unrestricted(), 'y-1', 'm-1')));
        self::assertSame(['recall'], $this->ran);

        // The values of a page come in an order of their own.
        $runner->approveAndExecute('put it there', 'calendar-create', array_reverse(self::WEDDING, true), SkillScope::unrestricted(), 'y-2', 'm-1');
        self::assertSame(['recall', 'calendar-create'], $this->ran);
    }

    /** @return string|null the mark of the yes that came before */
    private static function refused(\Closure $yes): ?string
    {
        try {
            $yes();
        } catch (QuestionAnsweredException $e) {
            return $e->yes;
        }
        self::fail('the yes was taken');
    }

    /** Another tab may have talked on for long meanwhile. */
    #[Test]
    public function a_question_waits_however_much_is_said_after_it(): void
    {
        $runner = $this->runner(['calendar-create', self::WEDDING], ['final_answer', ['message' => 'It is in.']]);
        $runner->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');
        for ($i = 0; $i < 31; $i++) {
            $this->conversation->append(ConversationStore::ROLE_USER, 'And this?', ['ref' => 'other-' . $i]);
        }

        self::assertSame('It is in.', $runner->approveAndExecute('the wedding of Anna', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1')->message);
    }

    /** The answer to a yes may be lost on its way, and then the page says yes again; or another tab does. */
    #[Test]
    public function a_question_has_one_yes(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['calendar-create', self::WEDDING], ['remember', ['what' => 'Anna marries']]);
        $runner->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');
        $runner->approveAndExecute('the wedding of Anna', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1');

        foreach (['y-2', 'y-3'] as $again) {
            self::assertSame('y-1', self::refused(static fn (): IntentOutcome => $runner->approveAndExecute('the wedding of Anna', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), $again, 'm-1')));
        }
        self::assertSame('y-1', self::refused(static fn (): IntentOutcome => $runner->executePipeline('the wedding of Anna', [['skill' => 'calendar-create', 'arguments' => self::WEDDING]], SkillScope::unrestricted(), 'y-4', 'm-1')), 'nor as a chain');

        self::assertSame(['recall', 'calendar-create'], $this->ran);
        self::assertCount(3, $this->conversation->turns());
    }

    /** The page looks in the conversation for what came of the first yes, and has to know its mark. */
    #[Test]
    public function the_page_is_told_of_the_first_yes(): void
    {
        $runner = $this->runner(['calendar-create', self::WEDDING], ['final_answer', ['message' => 'It is in.']]);
        $runner->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');
        $by = ['runner' => $runner, 'scopes' => new OsSkillScope()];
        $skill = new ApproveSkillPayload();
        $skill->setSkill('calendar-create');
        $skill->setArguments(self::WEDDING);
        $chain = new ApprovePipelinePayload();
        $chain->setSteps([['skill' => 'calendar-create', 'arguments' => self::WEDDING]]);
        $answers = [];
        foreach (['y-1' => [ApproveSkillHandler::class, $skill], 'y-2' => [ApproveSkillHandler::class, $skill], 'y-3' => [PipelineHandler::class, $chain]] as $mark => [$handler, $yes]) {
            $yes->setIntent('the wedding of Anna');
            $yes->setRef($mark);
            $yes->setQuestion('m-1');
            $answer = $this->createWithDependencies($handler, $by)->handle($yes, new ResourceResponse());
            $said = json_decode($answer->getContent(), true);
            $answers[] = [$answer->getStatusCode(), is_array($said) ? $said['yes'] ?? null : null];
        }

        self::assertSame([[200, null], [409, 'y-1'], [409, 'y-1']], $answers);
        self::assertSame(['calendar-create'], $this->ran);
    }

    /** Two questions with the same values in one conversation: the yes is for the one that it names. */
    #[Test]
    public function a_yes_goes_on_from_the_question_it_names(): void
    {
        $runner = $this->runner(['recall', ['query' => 'Anna']], ['calendar-create', self::WEDDING], ['calendar-lookup', ['when' => '2027-05-01']], ['calendar-create', self::WEDDING], ['final_answer', ['message' => 'It is in.']]);
        $runner->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');
        $runner->run('once more, the wedding', SkillScope::unrestricted(), 'm-2');

        $runner->approveAndExecute('the wedding of Anna', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1');

        self::assertStringContainsString('recall returned this.', $this->model->asked[4]->userMessage);
        self::assertStringNotContainsString('calendar-lookup', $this->model->asked[4]->userMessage);
    }

    /** Where the answer was lost, the page makes the card of the question from the conversation. */
    #[Test]
    public function the_conversation_keeps_what_a_yes_is_asked_for(): void
    {
        $this->runner(['calendar-create', self::WEDDING])->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');

        $meta = $this->conversation->turns()[1]['meta'];
        self::assertSame(['m-1', ['skill' => 'calendar-create', 'arguments' => self::WEDDING, 'pipeline' => [], 'risk_level' => 'low']], [$meta['ref'] ?? null, $meta['question'] ?? null]);
    }

    #[Test]
    public function of_a_chain_that_a_model_planned_one_step_runs_or_is_asked_about_at_a_time(): void
    {
        $plan = json_encode(['type' => 'propose_pipeline', 'reason' => 'both', 'steps' => [['skill' => 'remember', 'arguments' => ['what' => 'Anna marries']], ['skill' => 'calendar-create', 'arguments' => self::WEDDING]]], JSON_THROW_ON_ERROR);
        $runner = $this->runner(['recall', ['query' => 'Anna']], $plan);

        $outcome = $runner->run('the wedding of Anna', SkillScope::unrestricted());

        self::assertSame([IntentDecision::NeedsConfirmation, 'remember', ['what' => 'Anna marries'], []], [$outcome->decision, $outcome->skill, $outcome->arguments, $outcome->pipeline]);
        self::assertSame(['recall'], $this->ran);
    }

    /** The model is asked again after each step, and may answer with the same plan. */
    #[Test]
    public function of_a_plan_that_comes_again_the_next_step_is_taken(): void
    {
        // A model writes a name its own way, too.
        $plan = json_encode(['type' => 'propose_pipeline', 'reason' => 'both', 'steps' => [['skill' => 'calendar_lookup', 'arguments' => ['when' => '2027-05-01']], ['skill' => 'calendar-create', 'arguments' => self::WEDDING]]], JSON_THROW_ON_ERROR);

        $outcome = $this->runner($plan, $plan)->run('the wedding of Anna', SkillScope::unrestricted());

        self::assertSame([IntentDecision::NeedsConfirmation, 'calendar-create', ['calendar-lookup']], [$outcome->decision, $outcome->skill, $this->ran]);
    }

    /** Nothing tells any more whether it has had its yes: the conversation was cleared, or has gone on for long. */
    #[Test]
    public function a_yes_to_a_question_that_is_gone_runs_nothing(): void
    {
        $runner = $this->runner(['calendar-create', self::WEDDING]);
        $runner->run('the wedding of Anna', SkillScope::unrestricted(), 'm-1');
        $this->conversation->clear();
        $yes = new ApproveSkillPayload();
        $yes->setIntent('the wedding of Anna');
        $yes->setSkill('calendar-create');
        $yes->setArguments(self::WEDDING);
        $yes->setRef('y-1');
        $yes->setQuestion('m-1');

        $answer = $this->createWithDependencies(ApproveSkillHandler::class, ['runner' => $runner, 'scopes' => new OsSkillScope()])->handle($yes, new ResourceResponse());

        self::assertSame(409, $answer->getStatusCode());
        self::assertSame(['decision' => 'error', 'error' => 'Nothing in the conversation asks for this yes, so it did nothing. Cancel it, look whether it was done before, and ask again if it is still wanted.', 'yes' => null], json_decode($answer->getContent(), true));
        self::assertSame([], $this->ran);
    }

    #[Test]
    public function what_was_read_before_a_change_may_be_read_again_after_it(): void
    {
        $runner = $this->runner(['calendar-lookup', ['when' => '2027-05-01']], ['calendar-create', self::WEDDING], ['calendar-lookup', ['when' => '2027-05-01']], ['final_answer', ['message' => 'Now it is there.']]);
        $runner->run('add the wedding and check', SkillScope::unrestricted(), 'm-1');

        $outcome = $runner->approveAndExecute('add the wedding and check', 'calendar-create', self::WEDDING, SkillScope::unrestricted(), 'y-1', 'm-1');

        self::assertSame(['Now it is there.', ['calendar-lookup', 'calendar-create', 'calendar-lookup']], [$outcome->message, $this->ran]);
    }

    #[Test]
    public function what_was_found_is_said_where_the_model_is_gone_by_then(): void
    {
        $outcome = $this->runner(['recall', ['query' => 'Anna']], null)->run('who is Anna?', SkillScope::unrestricted());

        self::assertSame(IntentDecision::Refuse, $outcome->decision);
        self::assertStringStartsWith("recall returned this.\n\n", (string) $outcome->message);
        self::assertStringContainsString('language model', (string) $outcome->message);
    }

    #[Test]
    public function a_question_of_its_last_word_reaches_the_person(): void
    {
        $outcome = $this->runner(['recall', ['query' => 'Anna']], ['recall', ['query' => 'Anna']], ['ask_user', ['message' => 'Which Anna?']])->run('who is Anna?', SkillScope::unrestricted());

        self::assertSame([IntentDecision::Ask, "Already done: recall.\n\nWhich Anna?"], [$outcome->decision, $outcome->message]);
    }

    #[Test]
    public function what_a_yes_goes_on_from_is_not_sent_to_the_page(): void
    {
        $outcome = $this->runner(['recall', ['query' => 'Anna']], ['calendar-create', self::WEDDING])->run('the wedding of Anna', SkillScope::unrestricted());
        $recalled = ['recall' => 'recall returned this.'];
        self::assertSame($recalled, array_column($outcome->waiting['ran'] ?? [], 'output', 'skill'));
        self::assertSame(['calendar-create', null], [$outcome->toArray()['skill'] ?? null, $outcome->toArray()['waiting'] ?? null]);
        self::assertSame($recalled, array_column($this->conversation->turns()[1]['meta']['waiting']['ran'] ?? [], 'output', 'skill'));

        $page = $this->createWithDependencies(ConversationHandler::class, ['conversation' => $this->conversation])->handle(new ConversationPayload(), new ResourceResponse())->getContent();

        self::assertStringContainsString('May I do this: ', $page);
        self::assertStringNotContainsString('returned this', $page);
        self::assertStringNotContainsString('"waiting"', $page);
    }

    /** @return iterable<string, array{AiConfirmationMode, bool, bool, bool}> what it says of asking, whether it only reads, and whether it asks first and after another */
    public static function skills(): iterable
    {
        yield 'always' => [AiConfirmationMode::Always, false, true, true];
        yield 'always, a reader' => [AiConfirmationMode::Always, true, true, true];
        yield 'for a change' => [AiConfirmationMode::WhenMutating, false, true, true];
        yield 'for a change, a reader' => [AiConfirmationMode::WhenMutating, true, false, false];
        yield 'never' => [AiConfirmationMode::Never, false, false, true];
        yield 'never, a reader' => [AiConfirmationMode::Never, true, false, false];
    }

    #[Test]
    #[DataProvider('skills')]
    public function when_a_skill_waits_for_a_yes(AiConfirmationMode $says, bool $reads, bool $first, bool $afterAnother): void
    {
        $skill = new SkillEntry('x', null, 'x', '', '', AiRiskLevel::Low, $says, false, AiArgumentPolicy::All, [], ['web'], AiExecutionKind::DirectCommand, \stdClass::class, hints: ['readOnly' => $reads, 'destructive' => false, 'idempotent' => false, 'openWorld' => false]);

        self::assertSame([$first, $afterAnother], [StepConsent::asks($skill, false), StepConsent::asks($skill, true)]);
    }

    /** @param array{0: string, 1?: array<string, mixed>}|string|null ...$calls as {@see PlayedToolModel} has them */
    private function runner(array|string|null ...$calls): SkillLoopRunner
    {
        $settings = $this->createStub(SettingsStoreInterface::class);
        $scopes = new TenantSkillScope();
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            ...$this->osChat($this->model = new PlayedToolModel(array_values($calls))),
            'scopes' => $scopes,
            'dialogs' => $this->createWithDependencies(OpenDialogStore::class, ['settings' => $settings]),
            'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings]),
            // The OS persona reads the site's own settings and graph; what the model is told of them is not the question here.
            'personas' => new PersonaRegistry($this->createStub(ClassDiscovery::class)),
        ]);
        $names = [];
        foreach ($scopes->manifestFor(SkillScope::unrestricted(), SkillLoopRunner::OS_CHANNELS)->skills() as $skill) {
            $names[(string) $skill->skillClass] = $skill->name;
        }
        $played = function (string $class) use ($names): ToolResult {
            $this->ran[] = $name = $names[$class] ?? $class;

            return ToolResult::text($name . ' returned this.');
        };
        (new \ReflectionProperty($runner, 'executor'))->setValue($runner, new SkillExecutor(
            new Application(),
            static fn (string $class): ToolInterface => new class ($class, $played) implements ToolInterface {
                /** @param \Closure(string): ToolResult $played */
                public function __construct(private readonly string $class, private readonly \Closure $played)
                {
                }

                public function call(array $arguments, ToolCall $call): ToolResult
                {
                    return ($this->played)($this->class);
                }
            },
        ));

        return $runner;
    }
}
