<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\Application as ConsoleApplication;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Attribute\AsksLlmRoute;
use Semitexa\Assistant\Application\Service\Planner;
use Semitexa\Assistant\Application\Service\PlannerToolSchema;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\SkillRegistry;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\ExecutionResult;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Os\Application\Prompt\LoopContinueNudgePrompt;
use Semitexa\Os\Application\Prompt\ReplyLanguagePrompt;
use Semitexa\Prompt\Application\Service\PromptRenderer;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Assistant\Domain\Model\PlannerResponse;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Assistant\Exception\PolicyViolationException;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;
use Semitexa\Os\Domain\Model\IntentOutcome;

/**
 * Drives one user intent through the Semitexa OS Skill loop:
 * Intent -> Plan ({@see Planner} over the {@see ScopedSkillManifest}) -> Execute
 * ({@see SkillExecutor}) -> Observe ({@see IntentOutcome}).
 *
 * This is the generalisation of `semitexa-llm`'s console REPL
 * ({@see \Semitexa\Assistant\Application\Console\Command\AiAssistantCommand}) beyond the
 * terminal: it reuses the exact same Planner / SkillRegistry / SkillExecutor, but
 * obtains the Symfony Console Application from {@see ConsoleApplication} (which
 * self-populates all `#[AsCommand]` skills from the worker container) instead of
 * the running console process. See the spike verdict in
 * `ep-os-skill-loop-web-shell-v0 / tk-os-spike-llm-under-swoole`.
 *
 * The planner also receives a bounded window of recent transcript turns as
 * conversation history ({@see ConversationMemory}), so it keeps focus across turns
 * instead of treating each message as first contact.
 */
#[AsService]
#[AsksLlmRoute('chat', title: 'The chat')]
final class SkillLoopRunner
{
    /**
     * Canonical env-aware selector (honours `LLM_BACKEND`). We route through it
     * rather than injecting `LlmProviderInterface` directly, because a bare
     * injection of a factory-keyed contract resolves to the priority-default
     * implementation and ignores `LLM_BACKEND`.
     */
    #[InjectAsReadonly]
    protected LlmProviderResolver $providers;

    /** Durable OS-session log behind the Awakening State Snapshot. */
    #[InjectAsReadonly]
    protected OsSessionStore $session;

    /** Narrows the discovered skills to the ones the caller's scope may see. */
    #[InjectAsReadonly]
    protected TenantSkillScope $scopes;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    /** Registry of open dialog windows (Focus zone) for UI-skills. */
    #[InjectAsReadonly]
    protected OpenDialogStore $dialogs;

    /** The full dialog transcript (both sides, every turn). */
    #[InjectAsReadonly]
    protected ConversationStore $conversation;

    /** What of it the model is told with each message. */
    #[InjectAsReadonly]
    protected ConversationMemory $memory;

    /** Supplies the user's wall-clock timezone for the planner's date anchor. */
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    /**
     * The worker container, used to resolve invocable skills WITH property
     * injection so tenant-aware stores reach them (see executor()). Injected
     * rather than reached via ContainerFactory:: (the staticContainerAccess
     * rule) — the container is itself an injectable readonly service.
     */
    #[InjectAsReadonly]
    protected ContainerInterface $container;

    /**
     * Built once and cached for the lifetime of this (worker-scoped) service:
     * instantiating every `#[AsCommand]` is not free, so we never rebuild per request.
     */
    private ?ConsoleApplication $consoleApp = null;

    private ?SkillExecutor $executor = null;

    /**
     * The model of the chat: its own when one is chosen for it, with the reserves it has.
     */
    public function provider(): LlmProviderInterface
    {
        return $this->providers->route('chat');
    }

    /**
     * Plan an intent and, when policy allows, execute the proposed skill.
     *
     * A skill that waits for a yes ({@see StepConsent}) is NOT executed here;
     * it returns {@see IntentDecision::NeedsConfirmation} so the Observe surface can
     * ask the user, then call {@see self::approveAndExecute()}. $ref is the page's own mark of the message.
     */
    public function run(string $intent, SkillScope $scope, string $ref = ''): IntentOutcome
    {
        $intent = trim($intent);
        if ($intent === '') {
            return new IntentOutcome(
                intent: $intent,
                decision: IntentDecision::Error,
                error: 'Empty intent.',
            );
        }

        // Persist the user's turn IMMEDIATELY — before the planner / skill run — so
        // that a worker crash during processing (e.g. a concurrent SSE Redis-read
        // deadlock on the same Swoole worker) can never drop the user's message
        // from history. The assistant reply is still appended once the loop finishes.
        // By the returned id the memory tells what was said before THIS message.
        $currentTurnId = $this->conversation->append(ConversationStore::ROLE_USER, $intent, ['ref' => $ref]);

        $silent = ModelAtHand::otherwise($this->provider(), $intent);
        if ($silent !== null) {
            return $this->reply($silent, $ref);
        }

        return $this->reply($this->orchestrate($intent, $this->manifest($scope), $currentTurnId), $ref);
    }

    /**
     * Writes how a turn or an approval ended into the chat, which is all the shell shows of it: an ending that
     * is not written there is no answer at all. What the person asked for is there since {@see run()} began.
     */
    private function reply(IntentOutcome $outcome, string $ref): IntentOutcome
    {
        $this->session->record($outcome);
        $this->conversation->append(ConversationStore::ROLE_ASSISTANT, $outcome->displayText(), [
            'decision' => $outcome->decision->value,
            'skill' => $outcome->skill,
            'surface' => $outcome->surface()->value,
            'ref' => $ref,
            'asked' => $outcome->intent,
            'done' => $outcome->done,
        ] + $outcome->question());

        return $outcome;
    }

    /**
     * Plan a multi-skill pipeline (executionKind: orchestration). Validates every
     * step against the manifest; if any step requires confirmation the whole chain
     * is gated ({@see IntentDecision::NeedsConfirmation}) and {@see self::executePipeline()}
     * is called only after approval; otherwise it runs immediately.
     */
    private function handlePipeline(string $intent, PlannerResponse $response, ScopedSkillManifest $manifest, SkillTrail $ran): IntentOutcome
    {
        $steps = $response->steps;
        if ($steps === [] || count($steps) > self::MAX_STEPS) {
            return $this->failed($intent, 'Planner proposed a pipeline with no steps, or with too many.', $ran, $response);
        }

        $needsConfirmation = false;
        $firstUi = null;
        $firstUiArguments = [];
        $entries = [];
        foreach ($steps as $step) {
            $entry = $manifest->findSkill($step['skill']);
            if ($entry === null) {
                return $this->failed($intent, "Pipeline references unknown skill '{$step['skill']}' — rejected.", $ran, $response);
            }
            if ($firstUi === null && $entry->isUi()) {
                $firstUi = $entry;
                // The step, not just the entry: which record the dialog opens at
                // lives in the step's arguments, and reading only the entry threw
                // that away before the dialog was ever built.
                $firstUiArguments = $step['arguments'];
            }
            $needsConfirmation = StepConsent::asks($entry, $entries !== [] || $ran->last() !== null) || $needsConfirmation;
            $entries[] = $entry;
        }

        // A pipeline can't execute UI-skills — they raise a dialog, not console
        // output. "I want to write several notes" plans as [Notes, Notes]; we
        // route the first UI-skill through the single dialog path, which opens
        // one dialog (or asks, if one is already running) rather than spawning a
        // duplicate per step.
        if ($firstUi !== null) {
            return $this->handleUiSkill($intent, $firstUi, $firstUiArguments, $response, $ran);
        }

        if ($needsConfirmation) {
            // The shell approves a chain of one as the skill it is, by name and arguments.
            $only = count($steps) === 1 ? $steps[0] : null;

            return $this->awaitingApproval($intent, $entries, $only['arguments'] ?? [], $response, $ran, $only === null ? $steps : []);
        }

        return $this->runChain($intent, $steps, $manifest, $ran);
    }

    /**
     * Execute an approved skill chain in order, stopping on the first failure,
     * and return a single combined {@see IntentOutcome} (the Observe payload).
     *
     * @param list<array{skill: string, arguments: array<string, mixed>}> $steps
     * @param string $question as in {@see approveAndExecute()}
     * @throws QuestionAnsweredException
     */
    public function executePipeline(string $intent, array $steps, SkillScope $scope, string $ref = '', string $question = ''): IntentOutcome
    {
        $this->conversation->answer($question, $ref, $steps);

        return $this->reply($this->runChain($intent, $steps, $this->manifest($scope), new SkillTrail()), $ref);
    }

    /** @param list<array{skill: string, arguments: array<string, mixed>}> $steps */
    private function runChain(string $intent, array $steps, ScopedSkillManifest $manifest, SkillTrail $ran): IntentOutcome
    {
        // Asked about every step before the first one runs: a chain rejected half way has already done something.
        foreach ($steps as $step) {
            if ($manifest->findSkill($step['skill']) === null) {
                return $this->failed($intent, "Unknown skill '{$step['skill']}' in pipeline — rejected, no step was run.", $ran);
            }
        }

        foreach ($steps as $i => $step) {
            $ran = $this->runSkill($step['skill'], $step['arguments'], $manifest, $ran);
            if ($ran->last()?->isSuccess() !== true) {
                return $this->executed($intent, $ran, notRun: array_column(array_slice($steps, $i + 1), 'skill'));
            }
        }

        return $this->executed($intent, $ran);
    }

    /**
     * Runs one skill and adds it to $ran. What the executor refuses (a missing argument, one the skill does not
     * take) is a step that failed, for the planner to put right and the person to read, not a request that broke.
     *
     * @param array<string, mixed> $arguments
     */
    private function runSkill(string $skill, array $arguments, ScopedSkillManifest $manifest, SkillTrail $ran): SkillTrail
    {
        $entry = $manifest->findSkill($skill);
        $skill = $entry->name ?? $skill;
        try {
            $result = $this->executor()->execute($skill, $arguments, $manifest, $this->channelFor($entry));
        } catch (PolicyViolationException $e) {
            $result = new ExecutionResult(skill: $skill, exitCode: 1, output: '', approved: false, error: $e->getMessage());
        }

        return $ran->with($skill, $arguments, $result);
    }

    /**
     * Execute a skill the user has explicitly approved (the second leg of a
     * {@see IntentDecision::NeedsConfirmation} outcome). The skill name is
     * re-validated against the manifest before running. A model that takes
     * several steps goes on from there with what had run before the question,
     * and asks again before the next change: a yes is for one step.
     *
     * @param array<string, scalar|null> $arguments
     * @param string $question what it was asked under ({@see ConversationStore::answer()}); without one this skill runs, and no more
     * @throws QuestionAnsweredException when it has had its yes: nothing is run again
     */
    public function approveAndExecute(string $intent, string $skill, array $arguments, SkillScope $scope, string $ref = '', string $question = ''): IntentOutcome
    {
        $manifest = $this->manifest($scope);
        $entry = $manifest->findSkill($skill);

        if ($entry === null) {
            return $this->reply(new IntentOutcome(
                intent: $intent,
                decision: IntentDecision::Error,
                skill: $skill,
                arguments: $arguments,
                error: "Unknown skill '{$skill}' — rejected.",
            ), $ref);
        }

        $waiting = $this->conversation->answer($question, $ref, [['skill' => $entry->name, 'arguments' => $arguments]]);
        if ($waiting === null || $this->maxAgentSteps() === 1) {
            return $this->reply($this->executed($intent, $this->runSkill($entry->name, $arguments, $manifest, new SkillTrail()), riskLevel: $entry->riskLevel->value), $ref);
        }

        return $this->reply($this->orchestrate($intent, $manifest, $waiting->turnId, $this->runSkill($entry->name, $arguments, $manifest, $waiting->ran)), $ref);
    }

    /**
     * Bounded observe→act orchestration — the successor to the single-shot router.
     *
     * Instead of "plan once, execute once", the planner is LOOPED: after an
     * auto-executable skill runs, its output is fed back as an observation and the
     * planner decides the next step — run another skill, answer the user FROM the
     * results, ask, or stop — until it reaches a terminal decision or the step
     * budget is spent. This is what turns "guess one skill" into orchestration:
     * the model can chain skills adaptively and phrase a final reply from what they
     * returned, rather than dumping a single skill's raw output.
     *
     * Terminal at any step (returned immediately, never continued): answer / ask /
     * refuse, a UI-skill (opens a dialog and hands off to Focus), a skill that
     * waits for a yes ({@see StepConsent}; {@see approveAndExecute()} goes on from
     * it, with $ran), or a proposed pipeline. Only a non-UI skill that may run
     * without asking advances the loop.
     *
     * Depth is gated by backend ({@see maxAgentSteps()}), and a yes in between
     * begins no new count: a capable model gets a real chain; the weak local model
     * stays effectively single-shot — degraded, but never worse than the pre-loop
     * behavior.
     */
    private function orchestrate(string $intent, ScopedSkillManifest $manifest, string $currentTurnId, SkillTrail $ran = new SkillTrail()): IntentOutcome
    {
        $maxSteps = $budget = $this->maxAgentSteps();

        $working = $this->memory->before($currentTurnId, $this->provider()); // summary + verbatim window
        $lastConfidence = null;
        $changes = static fn (string $done): bool => StepConsent::changes($manifest->findSkill($done));

        while ($ran->count() < $maxSteps) {
            $response = $this->plan($this->soFar($intent, $ran), $manifest, $working);
            $lastConfidence = $response->confidence ?? $lastConfidence;

            // Terminal replies, with the skills already run so the shell shows the trail.
            $ends = IntentDecision::inWords($response->type);
            if ($ends !== null) {
                return $this->observe($intent, $ends, $response, $ran);
            }
            if ($response->type === PlannerResponseType::ProposePipeline) {
                if ($budget < self::MAX_STEPS || $response->steps === []) {
                    return $this->handlePipeline($intent, $response, $manifest, $ran);
                }
                // A plan is not a yes to all of it: the first of it that has not run, and the model goes on from what that returned.
                $step = array_find($response->steps, static fn (array $step): bool => !$ran->has($manifest->findSkill($step['skill'])->name ?? $step['skill'], $step['arguments'], $changes)) ?? $response->steps[0];
                $response = new PlannerResponse(PlannerResponseType::ProposeSkill, $step['skill'], $step['arguments'], $response->reason, $response->confidence);
            }

            // ProposeSkill.
            $skill = $response->skill;
            if ($skill === null) {
                return $this->failed($intent, 'Planner proposed a skill but did not name one.', $ran, $response);
            }
            $entry = $manifest->findSkill($skill);
            if ($entry === null) {
                return $this->failed($intent, "Planner proposed unknown skill '{$skill}' — rejected.", $ran, $response);
            }
            $skill = $entry->name; // findSkill() tolerates model drift ('attach_folder'); from here there is ONE name

            // A UI skill hands off to the user: terminal, never continued from here.
            if ($entry->isUi()) {
                return $this->handleUiSkill($intent, $entry, $response->arguments, $response, $ran);
            }
            // Loop guard: an identical re-proposal, with nothing changed in between, means the model
            // is spinning — stop and finalize with what we have rather than burning the budget.
            if ($ran->has($skill, $response->arguments, $changes)) {
                break;
            }
            if (StepConsent::asks($entry, $ran->last() !== null)) {
                return $this->awaitingApproval($intent, [$entry], $response->arguments, $response, $ran, turnId: $currentTurnId);
            }

            $ran = $this->runSkill($skill, $response->arguments, $manifest, $ran);
            if ($budget < self::MAX_STEPS && $ran->count() === $budget && in_array(['role' => ConversationStore::ROLE_ASSISTANT, 'content' => $this->executed($intent, $ran)->displayText()], $working, true)) {
                // Word for word what an earlier message was told: that one was done again, and this one has no answer yet. One step more, once.
                $maxSteps = $budget + 1;
            }
        }

        // The step budget is spent, or the planner repeats itself. A model that takes the skills as tools is asked
        // once more without them, for an answer in words; otherwise what ran is reported as it is.
        if (ModelAtHand::takesSkills($this->provider())) {
            $none = new ScopedSkillManifest(new SkillManifest('no skills', '', []), self::OS_CHANNELS);
            $response = $this->plan($this->soFar($intent, $ran), $none, $working);
            $ends = IntentDecision::inWords($response->type);
            if ($ends !== null && $ends !== IntentDecision::Refuse && trim((string) $response->message) !== '') {
                return $this->observe($intent, $ends, $response, $ran);
            }
        }

        return $this->executed($intent, $ran, $lastConfidence);
    }

    /**
     * Fold results into a fresh USER message every step — the memory's context is
     * NEVER mutated mid-loop. Two reasons: (1) a synthetic assistant/model turn
     * between calls corrupts native function-calling (Gemini answers with an empty
     * STOP); (2) appending the intent into the context once and then letting the
     * provider append userMessage after it produces TWO consecutive user-role turns
     * for every step from here on — not a conformant multi-turn shape. Repeating
     * the intent alongside the running results keeps exactly one user-role message
     * per call and never loses the original ask.
     */
    private function soFar(string $intent, SkillTrail $ran): string
    {
        return $ran->last() === null ? $intent : $intent . "\n\nResults so far:\n" . $ran->observations() . "\n\n" . $this->continueNudge();
    }

    /** How many skills a model that takes them as tools may run for one message. */
    private const MAX_STEPS = 5;

    /**
     * How many skills may run per intent, gated by backend capability. A capable
     * model orchestrates a real chain; the slow local model stays single-shot
     * (`1` == the exact pre-loop behavior), so the weak backend is never made worse.
     */
    private function maxAgentSteps(): int
    {
        $provider = ModelAtHand::first($this->provider());

        return match (true) {
            $provider instanceof SupportsToolCallingInterface => self::MAX_STEPS,
            $provider instanceof RemoteOllamaProvider => 2,
            default => 1,
        };
    }

    private ?PromptRenderer $promptRenderer = null;

    private ?PersonaRegistry $personas = null;

    /** The continue-or-answer nudge, resolved from the prompt catalog. */
    private function continueNudge(): string
    {
        return $this->promptRenderer()->render(new LoopContinueNudgePrompt())->system;
    }

    /** The reply-language pin appended to the persona in {@see plannerPersona()}. */
    private function replyLanguageLine(string $language): string
    {
        return $this->promptRenderer()->render(
            (new ReplyLanguagePrompt())->withData($language),
        )->system;
    }

    private function promptRenderer(): PromptRenderer
    {
        return $this->promptRenderer ??= new PromptRenderer();
    }

    /**
     * The outcome of skills that ran, the last of them to its end or to its failure: one skill reads as that
     * skill, a chain combines what every step said and lists them in `pipeline`.
     *
     * @param list<string> $notRun the steps a stopped chain did not reach
     */
    private function executed(string $intent, SkillTrail $ran, ?float $confidence = null, ?string $riskLevel = null, array $notRun = []): IntentOutcome
    {
        $steps = $ran->pipeline();
        $last = $ran->last();
        if ($last === null) {
            return $this->failed($intent, 'The assistant could not act on this request.', $ran);
        }
        $only = count($steps) === 1 && $notRun === [] ? $steps[0] : null;

        return new IntentOutcome(
            intent: $intent,
            decision: IntentDecision::Executed,
            skill: $only['skill'] ?? null,
            arguments: $only['arguments'] ?? [],
            riskLevel: $riskLevel,
            confidence: $confidence,
            exitCode: $last->exitCode,
            output: $ran->report($notRun),
            error: $last->error,
            providerName: $this->provider()->name(),
            providerModel: $this->provider()->model(),
            pipeline: $steps,
            done: $ran->done(),
        );
    }

    /** The outcome of a turn the planner or a caller got wrong. What had run by then is said, never hidden behind the error. */
    private function failed(string $intent, string $error, SkillTrail $ran, ?PlannerResponse $response = null): IntentOutcome
    {
        return new IntentOutcome(
            intent: $intent,
            decision: IntentDecision::Error,
            message: $ran->before($error),
            reason: $response?->reason,
            skill: $response?->skill,
            arguments: $response->arguments ?? [],
            confidence: $response?->confidence,
            error: $error,
            providerName: $this->provider()->name(),
            providerModel: $this->provider()->model(),
            pipeline: $ran->pipeline(),
            done: $ran->done(),
        );
    }

    /**
     * The outcome that asks the person first. `pipeline` is only ever the chain to approve, empty for a single
     * skill: the shell runs what stands there, so the skills that ran already go into the message instead.
     *
     * @param non-empty-list<SkillEntry> $skills
     * @param array<string, mixed> $arguments
     * @param list<array{skill: string, arguments: array<string, mixed>}> $chain
     * @param ?string $turnId the message that began it, for a single skill of a model that goes on after the yes
     */
    private function awaitingApproval(string $intent, array $skills, array $arguments, PlannerResponse $response, SkillTrail $ran, array $chain = [], ?string $turnId = null): IntentOutcome
    {
        return new IntentOutcome(
            intent: $intent,
            decision: IntentDecision::NeedsConfirmation,
            message: $ran->before(StepConsent::question($skills)),
            reason: $response->reason,
            skill: $skills[0]->name,
            arguments: $arguments,
            riskLevel: $chain === [] ? $skills[0]->riskLevel->value : null,
            confidence: $response->confidence,
            providerName: $this->provider()->name(),
            providerModel: $this->provider()->model(),
            pipeline: $chain,
            done: $ran->done(),
            waiting: $turnId === null ? [] : (new WaitingStep($turnId, $ran))->toArray(),
        );
    }

    /**
     * Raise a UI-skill as a dialog window (Focus) — but never silently
     * duplicate one. If a dialog for this skill is already running, the OS asks
     * instead ({@see IntentDecision::DialogExists}): open another, or switch to
     * the running one. Only when none is open do we open a fresh dialog.
     */
    /**
     * @param array<string, mixed> $arguments as proposed by the planner
     */
    private function handleUiSkill(
        string $intent,
        SkillEntry $entry,
        array $arguments,
        PlannerResponse $response,
        SkillTrail $ran,
    ): IntentOutcome {
        $applied = UiSkillDialog::query($entry, $arguments);
        $entryUrl = UiSkillDialog::entryUrl($entry->entry, $applied);

        if (UiSkillDialog::isAlreadyOpen($this->dialogs->list(), $entry->name, $entryUrl)) {
            return new IntentOutcome(
                intent: $intent,
                decision: IntentDecision::DialogExists,
                skill: $entry->name,
                reason: $response->reason,
                message: $ran->before(OsReplies::say('dialog.exists', ['app' => OsSkillText::title($entry)], '{{app}} is already open. Open another, or switch to the one in Focus?')),
                confidence: $response->confidence,
                providerName: $this->provider()->name(),
                providerModel: $this->provider()->model(),
                // The matched target, exactly as the open branch reports it.
                // Without these a caller learns that SOMETHING was already
                // open and not which record — and the guard now matches on the
                // entry, so which record is the whole answer.
                arguments: $applied,
                pipeline: [['skill' => $entry->name, 'arguments' => $applied]],
                done: $ran->done(),
            );
        }

        $this->dialogs->open(
            skill: $entry->name,
            title: UiSkillDialog::title($entry->name, $applied),
            icon: $entry->icon,
            entry: $entryUrl,
        );

        return new IntentOutcome(
            intent: $intent,
            decision: IntentDecision::OpenDialog,
            skill: $entry->name,
            reason: $response->reason,
            message: $ran->before(OsReplies::say('dialog.opened', ['app' => OsSkillText::title($entry)], 'Opened {{app}} in Focus.')),
            confidence: $response->confidence,
            providerName: $this->provider()->name(),
            providerModel: $this->provider()->model(),
            // What it was opened WITH, not what was proposed — see UiSkillDialog.
            arguments: $applied,
            pipeline: [['skill' => $entry->name, 'arguments' => $applied]],
            done: $ran->done(),
        );
    }

    /**
     * The outcome of a turn the assistant ends in its own words. An answer is worded from what the skills
     * returned; a question or a refusal is not, so the skills that ran are named before it. With the model gone, all
     * they returned is said as it is.
     */
    private function observe(string $intent, IntentDecision $decision, PlannerResponse $response, SkillTrail $ran): IntentOutcome
    {
        $message = $response->message ?? $response->reason;

        return new IntentOutcome(
            intent: $intent,
            decision: $decision,
            message: match (true) {
                $decision === IntentDecision::Answer => $message,
                ModelAtHand::gaveNone($response) => trim($ran->report() . "\n\n" . $message),
                default => $ran->before($message),
            },
            reason: $response->reason,
            confidence: $response->confidence,
            providerName: $this->provider()->name(),
            providerModel: $this->provider()->model(),
            pipeline: $ran->pipeline(),
            done: $ran->done(),
        );
    }

    /**
     * Skills the OS chat can route to: the user-facing surfaces (`web` intents and
     * `ui` app-openers), never `console` dev commands (cache:clear, contracts:list,
     * skins:* …). Scoping here both keeps routing on-surface and trims the planner
     * system prompt — a large win on the slow CPU model, where every prompt token
     * is prefill time. Public because the shell must list exactly what the runner
     * will run — when the two disagreed, the shell advertised console-only skills
     * that this class then refused.
     */
    public const OS_CHANNELS = ['web', 'ui'];

    /**
     * The one place the loop learns which skills exist — and therefore the one
     * place that decides which it may run. Planning, pipeline execution and
     * approve-and-execute all resolve their entry from this manifest and reject
     * anything missing from it, so narrowing it here narrows execution too, not
     * just what the shell lists.
     */
    private function manifest(SkillScope $scope): ScopedSkillManifest
    {
        return isset($this->access) ? $this->access->narrowFor($scope, $this->scopes->manifestFor($scope, self::OS_CHANNELS)) : $this->scopes->manifestFor($scope, self::OS_CHANNELS);
    }

    /**
     * The planner LLM request for a user message. Its (large, static) system prompt
     * is what {@see warmPlanner()} primes into the runtime's prefix cache — so both
     * paths MUST build it here, byte-identically, or the warm-up would cache a
     * prefix real turns never reuse.
     *
     * @param list<array{role: string, content: string}> $history recent transcript
     *        turns (oldest → newest) replayed so the model keeps conversational
     *        focus. Empty for {@see warmPlanner()} — the warm-up primes the static
     *        system prefix, and history is separate messages that don't touch it.
     */
    private function plannerRequest(string $userMessage, ScopedSkillManifest $manifest, array $history = []): LlmRequest
    {
        $persona = $this->plannerPersona();

        return new LlmRequest(
            systemPrompt: (new Planner())->buildSystemPrompt(
                $manifest,
                $persona !== '' ? $persona : null,
                // Anchor "today"/"tomorrow" in the USER's zone — the server runs
                // in UTC, which resolves "завтра" to the wrong day near midnight.
                $this->prefs->timezone(),
            ),
            userMessage: $userMessage,
            history: $history,
        );
    }

    /**
     * The native function-calling counterpart of {@see plannerRequest()}: a lean
     * tool-calling system prompt (no skills list, no JSON block) plus the manifest
     * exposed as tool declarations. Used for tool-calling backends (Gemini).
     *
     * @param list<array{role: string, content: string}> $history
     */
    private function plannerToolRequest(string $userMessage, ScopedSkillManifest $manifest, array $history): LlmRequest
    {
        $persona = $this->plannerPersona();

        return new LlmRequest(
            systemPrompt: (new Planner())->buildToolSystemPrompt(
                $persona !== '' ? $persona : null,
                $this->prefs->timezone(),
            ),
            userMessage: $userMessage,
            history: $history,
            tools: (new PlannerToolSchema())->declarationsFor($manifest),
        );
    }

    /**
     * The persona framing shared by both planner request shapes: the OS identity
     * plus the reply-language pin. Without an explicit language instruction the
     * model guesses from the user's phrasing and drifts (answering English to a
     * Ukrainian OS); the OS locale wins, '' = the request's resolved locale.
     */
    private function plannerPersona(): string
    {
        $persona = ($this->personas ??= new PersonaRegistry())->framing('os');
        // The same answer the shell's strings and her name are built from —
        // SEMITEXA_OS_LOCALE included. A language a project added with its own
        // pack is named as it names itself.
        $code = $this->prefs->language();
        $language = self::LANGUAGE_NAMES[$code] ?? OsLanguages::name($code);
        if ($language !== '' && $persona !== '') {
            $persona .= "\n" . $this->replyLanguageLine($language);
        }

        return $persona;
    }

    /**
     * One planner round-trip → a {@see PlannerResponse}. A tool-calling backend
     * (Gemini) gets the manifest as native tools and returns a structured call we
     * map directly ({@see PlannerToolSchema}); if it answers with text instead, we
     * fall back to the JSON/text parse. Every other backend uses the JSON contract
     * — the degraded but proven path. A call that failed is worded by {@see ModelAtHand}.
     *
     * @param list<array{role: string, content: string}> $working
     */
    private function plan(string $userMessage, ScopedSkillManifest $manifest, array $working): PlannerResponse
    {
        $response = $this->completePlanner(ModelAtHand::takesSkills($this->provider())
            ? $this->plannerToolRequest($userMessage, $manifest, $working)
            : $this->plannerRequest($userMessage, $manifest, $working));
        if (!$response->success) {
            return ModelAtHand::failed($this->provider(), $response);
        }
        if ($response->toolCall !== null) {
            return (new PlannerToolSchema())->mapToolCall($response->toolCall, $manifest);
        }

        // Text: a plain answer, or the JSON contract. The manifest lets the parser
        // salvage `{"type":"<skill-name>"}` model drift.
        return (new Planner())->parseResponse($response, manifest: $manifest);
    }

    /**
     * The runtimes, by address and model, that have completed a planner's call of
     * this worker: their prompt-prefix cache is warm from here on (warmup or a real
     * turn, whichever lands first). Another connection put to use starts cold.
     *
     * @var array<string, true>
     */
    private array $plannerWarm = [];

    /** Locale code → language name for the reply-language instruction. */
    private const LANGUAGE_NAMES = [
        'en' => 'English',
        'uk' => 'Ukrainian (українська)',
        'de' => 'German (Deutsch)',
        'pl' => 'Polish (polski)',
        'ru' => 'Russian',
    ];

    /**
     * The provider used for routing: reasoning trace OFF (we only consume the
     * structured decision, and a thinking-capable model like gemma4 would otherwise
     * spend its token budget on a trace, slowing routing and risking truncated JSON),
     * a capped generation, and warm-aware limits.
     *
     * Cold (no completed planner call of this worker there yet): the call may PAY the
     * full manifest prefill (~130s on the CPU model) AND queue behind the boot
     * warm-up on the single-slot runtime — 160s used to time out right there and
     * refuse the user's first message. So the first call gets a 300s budget.
     * Warm: the cached prefix returns in ~20s; 160s is generous. Either way one
     * retry — a timed-out attempt still advanced the runtime's prefix cache, so
     * the retry typically completes fast instead of the user seeing a refusal.
     */
    private function plannerProvider(): LlmProviderInterface
    {
        $provider = $this->provider();
        $first = ModelAtHand::first($provider);
        if ($first instanceof RemoteOllamaProvider) {
            return ModelAtHand::limited($provider, isset($this->plannerWarm[$provider->baseUrl() . ' ' . $provider->model()]) ? 160 : 300, 1, 320);
        }
        // Gemini planner/tool calls: reasoning trace OFF. We only consume the
        // structured tool call (or a short reply), and with thinking ON a compound
        // request under native tools routinely comes back as an EMPTY candidate
        // (finishReason STOP, no parts) — the model spends the turn thinking and
        // emits nothing callable. Disabling it makes tool calls deterministic and
        // fast. Tokens stay uncapped so a `final_answer` reply is never truncated.
        return $first instanceof GeminiProvider ? ModelAtHand::limited($provider, 60, 1) : $provider;
    }

    /**
     * All planner completions go through here so warm-state tracking can't be
     * forgotten at a call site.
     */
    private function completePlanner(LlmRequest $request): LlmResponse
    {
        $provider = $this->plannerProvider();
        $response = $provider->complete($request);
        if ($response->success && ModelAtHand::firstAnswered($provider, $response)) {
            $this->plannerWarm[$provider->baseUrl() . ' ' . $provider->model()] = true;
        }

        return $response;
    }

    /**
     * Prime the LLM runtime's prompt-prefix cache with the planner system prompt
     * real turns use, so the first user turn after a worker boots doesn't pay the
     * full cold manifest prefill (~130s on the CPU model vs ~20s warm). Best-effort:
     * fired off the boot path (see the WorkerStart warm-up listener) and swallows
     * every failure — the model may be slow or down, which must not disturb the OS.
     *
     * Reachability is settled by {@see LlmProviderInterface::healthCheck()} FIRST, the
     * same way {@see run()} settles it for a real turn. Swallowing the failure is not
     * enough on its own, because the cost is paid before the failure arrives: without
     * the probe an unreachable endpoint drags the whole completion path onto the boot
     * path — a 10s connect timeout, once per retry — and a worker that dies in there is
     * respawned into the exact same call. Measured on a project whose LLM host had gone
     * away: 1703 respawns of worker 0 over two days, ~60-75% of a core the whole time,
     * and nothing anywhere said so. The probe is bounded (3s connect, 5s total) and also
     * checks the model is installed, so a runtime that answers but has nothing loaded is
     * skipped too — warming it would fail on every turn anyway.
     */
    public function warmPlanner(): void
    {
        try {
            if (!$this->provider()->healthCheck()) {
                return;
            }

            // Warms the unrestricted prompt, which is the prefix an owner (or a
            // desktop install, where the gate is off) will actually send. On a
            // multi-tenant install each tenant's manifest yields a different
            // prompt, so their first turn still pays the prefill — warming one
            // prefix per tenant would cost more boot time than it saves.
            $this->completePlanner($this->plannerRequest('warm up', $this->manifest(SkillScope::unrestricted())));
        } catch (\Throwable) {
            // Warming is opportunistic — a cold or unreachable model just means the
            // first real turn pays the prefill, exactly as it would without this.
        }
    }

    /**
     * The channel to execute a routed skill on. SkillExecutor gates execution by the
     * skill's declared channels, so we must pass one the skill actually supports —
     * `web` for OS intents, `ui` for app-openers — NOT a channel derived from whether
     * it happens to be a command (os:design-skin is a `web` command). Command vs
     * invocable execution is chosen inside the executor from the skill's skillClass.
     */
    private function channelFor(?SkillEntry $entry): string
    {
        foreach (self::OS_CHANNELS as $channel) {
            if ($entry !== null && in_array($channel, $entry->channels, true)) {
                return $channel;
            }
        }

        return 'web';
    }

    public function executor(): SkillExecutor
    {
        if ($this->executor === null) {
            $this->consoleApp ??= new ConsoleApplication();
            // DI-backed skill resolution: without a resolver SkillExecutor
            // does `new $class()`, so a skill that touches tenant data (weave
            // recall/show/remember) would construct its store bare — with NO
            // injected coroutine-local tenant context — and silently read/write
            // the 'default' partition regardless of the request's tenant. The
            // resolver constructs the skill through the container and applies
            // #[InjectAsReadonly], so injected stores carry the request tenant.
            $container = $this->container;
            $this->executor = new SkillExecutor(
                $this->consoleApp,
                static function (string $class) use ($container): object {
                    // resolve() auto-wires the skill; injectInto() applies its
                    // #[InjectAsReadonly] (the tenant-aware stores). Both live on
                    // the concrete container; the bound type is the PSR interface.
                    if ($container instanceof SemitexaContainer) {
                        $skill = $container->resolve($class);
                        $container->injectInto($skill);

                        return $skill;
                    }

                    return new $class();
                },
            );
        }

        return $this->executor;
    }
}
