# Changelog

Changes to `semitexa/os` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2027.01.02.0615 — 2027-01-02

### Added
- People sign in and sign up through a provider, where the project has a package for one with its keys set, and `SEMITEXA_OS_EXTERNAL_SIGN_IN_URL` names where the provider sends them back: `https://<site>/os/sign-in/{provider}/callback`. Without these nothing changes. The buttons are offered on the host of that address only. The packages for GitHub and GitLab (`semitexa/auth-github`, `semitexa/auth-gitlab`) are not released yet; until they are, a project can have a class of its own of `ExternalSignInProviderInterface` (`semitexa/auth`).
  - Only an address that the provider has confirmed is taken. A new account is made only where the site takes new accounts.
  - Where the address already has an account here, nothing is connected by itself: the person is asked whether the account is theirs, and proves it with its password. An account without one is proven by signing in to it at that moment through a provider it is connected to.
  - Settings has "Ways to sign in": what is connected and when it was used, a button to add another and one to disconnect. The only way in to an account without a password cannot be disconnected.
  - A password reset and switching the account off end every such connection.
  - `bin/semitexa system:doctor` (`os.external-sign-in`) says when that address is set and is not one a provider can send people back to.

### Changed
- Settings of an account without a password says so instead of asking for the current one.
- The assistant takes several steps for one message with Claude, ChatGPT and other models that take tools, as it did with Gemini alone: it goes on from what a skill returned and answers in its own words, where it showed the skill's raw output before. Five skills run for one message at most, with the yeses in between counted in; then it answers from what it has. A chain that such a model plans ahead is taken step by step too. Where the model gives no answer half way, what the skills had returned by then is shown.
- The assistant asks before a change that it came to by itself. What a person asked for in their own words still runs at once where the skill says `confirmation: Never`. After a skill has run for that message, every skill that is not marked `readOnly: true` waits for a yes, whatever it says: what the assistant has read may have been written by somebody else. **Mark the skills of your project that only read with `#[AsTool(readOnly: true)]`**, or the assistant asks before them too; the deprecated `#[AsAiSkill]` cannot say it.
- The question before a skill names it in the person's language and shows the values it is to run with. After a yes the assistant goes on with what it was doing, and asks again before the next change. A question has one yes: where its answer was lost on the way, the chat finds it in the conversation and shows what was asked next, and the same yes sent again runs nothing and gets a 409, as does a yes to something else than was asked, or to a question that is not in the conversation any more. A question that has just come takes no press for half a second: that one was meant for what stood there before.
- Adding an event to the calendar (`calendar-create`) asks first, with the title and the time the assistant understood.
- Each person has a memory of their own in the console, as they have a conversation: what they told the assistant, the folders they attached, what they added in the Workspace and what the assistant noticed in their conversation are read by nobody else, and the assistant answers each of them from their own. The Workspace shows it beside the map of the site's content, which the staff read and nobody changes there.
  - What a site's console remembered while it had one memory for everybody goes, once, to the site's owner or the admin who opens the assistant or the Workspace first. Until then nobody is shown it. On one of several sites of an installation it waits for an admin of that site: the server's owner does not get it.
  - A desktop whose sign-in is off has one memory, as before. Whoever signs in to it from another machine has their own, and does not get the desktop's.
  - A project with a graph store of its own in place of `semitexa/weave`'s has to let it keep accounts apart (`OwnedGraphStoreInterface`). Without that the console remembers nothing for people who sign in: the Workspace answers with an error, and the assistant goes on without a memory.

### Fixed
- The conversation of the time before people had accounts went for good to the first admin who opened the chat. On one of several sites of an installation that could be the server's owner, and on a desktop somebody who signs in to it from another machine. On such a site it waits for an admin of that site now, and a desktop's stays at the desktop. Nor does a scheduled task take it any more, which could report to the console of a site before any admin opened it; nobody could read it then.
- Whoever signed in at `/uk/os/login` and had picked no language got a desktop in Ukrainian with every window, and the assistant's questions, in the site's default language. The console speaks the language of the page they signed in on now, until they pick another in Settings. Who is signed in already gets it with their next sign-in. `SEMITEXA_OS_LOCALE` goes before it, and so does the language that the site's owner or an admin has had.
- A sign-in failed when the console could not read or write the name it greets by. It succeeds now, and the name is kept at the next one.

## 2027.01.01.1608 — 2027-01-01

### Changed
- Whoever confirms their address is signed in at once. In the browser they signed up in, the page the mailed link opens has one button, "Confirm and sign in", and asks for no password; the link works there by a secret in a cookie (`__Host-os-signup`) kept for an hour. Later, in another browser or on another device it asks for the password once, since the link alone does not show who typed it: a stranger may have signed up with that address. So it does where the browser did not say (`Sec-Fetch-Site`) that the sign-up form was sent from this host; a proxy has to let that header through. A copy of `signup.html.twig` in a project keeps working and keeps asking, though the mail says it need not; `passwordAsked` tells it when the field is not needed, and `signUpPath` where to send whoever did not sign up themselves.
- The forms of signing up and confirming are sent once when the button is pressed twice.
- A link that was used or has expired says so when it is opened, and not after the password was typed.
- The forms of signing up and confirming refuse a request that the browser says came from another site, a sibling subdomain included.
- The pages of signing in and signing up speak the language of the person: that of the address (`/uk/os/login`), else the one they chose on the site before (the `locale` cookie, where the site keeps one), else the one the site found for the request, else the first their browser asks for that the console has words in, else the site's own. On a site that has its language in the address, `/os/login` was always in the default one. `SEMITEXA_OS_LOCALE` still decides for everybody. The mail that confirms an address is in the language of the page.

## 2026.12.31.0130 — 2026-12-31

### Added
- The name and description of the Apps window (`semitexa/os-apps`) in English and Ukrainian.

### Changed
- The Users window takes its look from a stylesheet of its own, `css/users-app.css`, and no longer from attributes inside the page. It looks as it did.

### Fixed
- In a Ukrainian console Users, AI providers and Queues described themselves in English.
- The Prompts window asked the site for the theme every four seconds, and with the automatic theme it could change between light and dark by itself at night. It follows the theme as every other window does now.

## 2026.12.30.0435 — 2026-12-30

### Security
- After one person signed out and another signed in, the browser's Back showed the desktop or a window of the first, and what was pressed on that desktop was done as the second. Such a page is now shown only when the server says that the same account is signed in, and is loaded anew otherwise. Where the console asks for a sign-in, its pages and answers are sent with `Cache-Control: no-store`, unless a handler says otherwise.
- A desktop left open in another tab went on after somebody else signed in in the same browser: what was pressed there, or still waited in its chat, was done as the new person. Its requests are refused now, and it loads itself again.
- An access token or an application's connection made at the very moment of a password reset or a switch-off could outlive it, and worked for whoever had the old password. It is ended now, and the person reads why.
- When the end of an account's tokens could not be passed on after a password reset or a switch-off, its old tokens and connected applications went on working. They are refused now by the time they were made. Settings and the user's card do not list them as working, and they do not count towards the limit of 20 tokens. This needs the new column of `platform_user`: see the changelog of `semitexa/platform-user`.
- When something failed inside while a token was made or registration was switched, the person could read the database's own error text. They read plain words now.

### Added
- The top bar has an account button: it says as whom you are signed in, and has "Sign out". What a window saves by itself is stored first, and the browser asks about other unsaved text. The button is not there where the console asks for no sign-in, or while an owner acts as a user.
- In "AI providers" the models of a connection are chosen from the provider's own list: mark one or several, and say which is the main one. Names can still be typed, and where no list comes the window says why. A key typed for one provider or address is sent to another only when you press "Ask for the models".
- "Connect …?" names the account that is signed in. If it belongs to another site, "Sign in with another account" keeps the application's request for whoever signs in next, who is asked anew. The sign-in page also says when you are signed in with an account of another site.

### Fixed
- A window placed on a tall screen had its bottom buttons behind the taskbar on a lower one. The whole window stays in sight now, and goes back to its place when there is room. One that you put past the edge yourself stays there.
- Settings, Users, Prompts, Notes and the Terminal showed codes such as `rate_limit` or "Internal Server Error" when a request was refused. They say it in words now, in the person's language. If you changed the text `os.providers.script.asked-too-often`, change `os.window.asked-too-often` instead: it now serves all windows.
- Settings said that a password was not changed, or that a revoked token still works, when the server had failed halfway and it may have been done. It now says that the site did not tell, and which password to try.
- The Terminal wrote "(no output)" and "exit ?" for a command that the server refused to run. It shows the reason in one line.
- A new administrator could be greeted by the name another person had once given the console. Everybody is called by the name of their own account now, until they choose another. A name an administrator gave the console before names were personal is not used any more: they can set it again in Settings. Where nobody signs in, nothing changes.
- When a connection you allowed failed on the site, the application heard nothing. A known application is told `server_error` now, and for any other the desktop says it.
