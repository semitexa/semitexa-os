<?php

declare(strict_types=1);

namespace Semitexa\Os;

use Semitexa\Core\Attribute\Capability;

/**
 * What this package offers, for the capability catalog.
 *
 * The package ships no attributes of its own, so there is nothing for a
 * mechanism-level declaration to hang on — and without this the package is
 * invisible to anyone whose project has not installed it, which is precisely
 * the audience worth telling. The convention is one `Capabilities` class per
 * package: a definite place to look, and a definite place for a guard to check.
 *
 * Nothing reads this at runtime.
 */
#[Capability(
    id: 'os.shell',
    summary: 'An intent-first environment shell running the Intent to Plan to Execute to Observe loop over Skills, generalised beyond the terminal.',
    useWhen: 'The product is an environment where users state what they want and the system plans and carries it out, rather than clicking through fixed navigation.',
    avoidWhen: 'The product is a conventional web application with a known set of screens. A shell adds a planning loop nobody asked for.',
    replaces: [
        'a bespoke dashboard wiring every action to its own route and button',
        'a command palette that maps typed text to a hard-coded list of actions',
    ],
)]
#[Capability(
    id: 'os.app',
    summary: 'An app of the console that a site\'s members can open, each seeing only their own data: one window built from the UI kit, and one action behind its button and the assistant\'s tool.',
    useWhen: 'People who are not the site\'s staff (customers, members, testers) need their own small tool inside the console: notes, a list, a tracker, where one person must never see another\'s rows.',
    avoidWhen: 'The data is the site\'s, shared by its staff (an admin grid or a CMS page), or the screen is a public page outside the console.',
    replaces: [
        'a members-only page that filters its query by the signed-in user id by hand',
        'a window page that fetch()es its own JSON route and builds the table in JavaScript',
        'one controller for the button and a second, different code path for the assistant',
    ],
    seeAlso: 'os.shell',
    usage: <<<'USAGE'
        bin/semitexa make:os-app --module=Shelf --name=Reading --item=Book --write
        # generates, in src/modules/Shelf:
        #  ReadingBookResource   #[OwnerScoped] + #[TenantScoped]: reads filtered, writes stamped with the account
        #  ReadingBooks::add()   the one write, called by AddReadingBookForm (the button) and AddReadingBookTool (#[AsTool], audience: Members)
        #  ReadingApp            #[AsApp(entry: '/os/app/reading', audience: ToolAudience::Members)]
        #  ReadingAppPayload, ReadingBooksFeed   implement OsContentSurfaceInterface, OsMemberSurfaceInterface
        #  reading-app.html.twig {% extends '@project-layouts-Os/layouts/window.html.twig' %}: the form + component('platform.grid', {endpoint: '/os/app/reading/books'})
        #  ReadingIsolationTest  two accounts via asAccount(); fails if #[OwnerScoped] is removed
        bin/semitexa orm:sync && bin/semitexa server:restart
        USAGE,
)]
final class Capabilities
{
}
