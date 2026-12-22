<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\ToolAudience;

/**
 * The Settings UI-skill: a dialog for personalising the OS (v0: rename the
 * assistant). Like {@see NotesSkill}, it raises a persistent dialog rendered by
 * its `entry` route (`/os/app/settings`) in the Focus zone — nothing to "run",
 * just identity + entry. Opened via intent ("open settings", "preferences").
 */
#[AsApp(
    name: 'Settings',
    title: 'Settings',
    entry: '/os/app/settings',
    icon: 'settings',
    summary: 'Open Settings to personalise the OS — rename the assistant and more.',
    useWhen: 'The user wants to open settings or preferences, or to personalise/configure the OS.',
    // A member changes their own password here; what else Settings shows is
    // the handler's to narrow (the install's names are staff's).
    audience: ToolAudience::Members,
    // Where a person changes their password and ends a stolen session: no site turns it off.
    essential: true,
)]
final class SettingsSkill
{
}
