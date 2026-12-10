<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The Updates UI-skill: a "What's new" dialog showing the installed release
 * set, release notes for recently applied package changes, and the update run
 * history. Like {@see SettingsSkill} it is identity + entry only — the body is
 * rendered by `/os/app/updates`. Opened via intent ("what's new", "updates",
 * "update history").
 */
#[AsApp(
    name: 'Updates',
    title: 'Updates',
    entry: '/os/app/updates',
    icon: 'refresh-cw',
    summary: 'Open Updates to see what is new — applied changes, release notes, and update history.',
    useWhen: 'The user asks what is new, what changed, about updates, versions, or the update history.',
    // The install's versions and update runs, not a site's.
    operatorOnly: true,
)]
final class UpdatesSkill
{
}
