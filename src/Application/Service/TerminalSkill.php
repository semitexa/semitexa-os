<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The Terminal UI-skill: a dialog that hosts the console-skill surface. This is
 * where console skills (the `console` channel) live and run — keeping the raw
 * skill list out of the main intent-first UI (operator decision: console skills
 * belong in a terminal, not on screen). Entry route `/os/app/terminal`.
 */
#[AsApp(
    name: 'Terminal',
    title: 'Terminal',
    entry: '/os/app/terminal',
    icon: 'terminal',
    summary: 'Open a terminal to run console skills directly.',
    useWhen: 'The user wants a terminal, a console, or to run a console command/skill directly.',
    // The install's console skills; the gate refuses a site's admin too
    // (OsOperatorSurfaceInterface), this keeps the icon out of their launcher.
    operatorOnly: true,
)]
final class TerminalSkill
{
}
