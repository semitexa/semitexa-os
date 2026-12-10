<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The Prompts UI-skill: a live editor for the prompt catalog. It lists every
 * registered prompt and lets an operator override any prompt's system text for
 * the current tenant (with catalog fallback), backed by the semitexa-prompt
 * DB override layer. A UI-skill — identity + entry, nothing to "run"; its body
 * is rendered by `/os/app/prompts` and hosted in the Focus zone.
 */
#[AsApp(
    name: 'Prompts',
    title: 'Prompts',
    entry: '/os/app/prompts',
    icon: 'file-pen-line',
    summary: 'Browse and live-edit the prompt catalog; override any prompt for this tenant.',
    useWhen: 'The user wants to view, edit, customise or override the assistant\'s prompts.',
)]
final class PromptsSkill {}
