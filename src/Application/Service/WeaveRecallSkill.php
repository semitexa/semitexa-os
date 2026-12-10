<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolResult;

/**
 * Let the assistant read back the user's Weave — what they're working on, who
 * and what is in their world — so it can answer from the graph rather than
 * guessing. Read-only, no gate.
 */
#[AsTool(
    name: 'recall',
    summary: 'Recall what is in the user\'s world — their projects, people and connections — from their graph.',
    useWhen: 'The user asks about their own world: what they\'re working on, who they work with, what you know about them, or what relates to a given thing ("what am I working on?", "who do I work with?", "what do you know about me?", "what\'s connected to the coastal-house project?"). Put any focus term in `query` (optional; omit for an overview).',
    avoidWhen: 'The user wants to record something new (use remember), open an app, or is asking a general/world-knowledge question unrelated to their own graph.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['query'],
    argumentHints: [
        'query' => 'Optional focus term — the NAME of a thing/person; omit for a full overview.',
    ],
    surfaces: ['web'],
)]
final class WeaveRecallSkill implements ToolInterface
{
    /** Tenant-aware via container injection (SkillLoopRunner's DI resolver). */
    #[InjectAsReadonly]
    protected OsGraph $graph;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        return $this->graph->recall((string) ($arguments['query'] ?? ''));
    }
}
