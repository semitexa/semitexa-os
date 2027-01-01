# Semitexa OS

`semitexa/os`

An intent-first shell for a Semitexa application: you say what you want, the assistant plans it over the registered skills (`#[AsAiSkill]` from `semitexa/llm`), runs it, and shows the result; apps open as dialog windows on demand. The planner runs on `semitexa/llm`. The assistant is optional: `SEMITEXA_OS_ASSISTANT=off` (or `auto` with no model provider configured) leaves a shell of apps driven by clicks (it opens on the launcher, with no greeting, mode switch, intent bar, chat dock, suggestions or provider meter), where the intent, approve, suggestions, proactive and conversation routes answer 404 and no planner warm-up or weaver timer starts. The default is `on`.

## Install

Not included by the installer. Add it to an existing project from the project root:

```bash
docker compose run --rm --no-deps --user "$(id -u):$(id -g)" app composer require semitexa/os
bin/semitexa server:restart
bin/semitexa orm:sync
```

Composer also installs `semitexa/weave` and `semitexa/platform-user`. In web mode the shell requires a sign-in by default; create an account with `bin/semitexa user:add --email=… --role=owner`.

Who opens what, once sign-in is on:

- An owner opens everything, on every site.
- A site's admin opens the console on that site only, except the install's own apps: Terminal, Updates, Queues (and their skills) and AI providers are an owner's. Prompts stay open to them: prompt overrides are kept per site.
- A site's editor opens the chat, Notes, Calendar, Settings and the CMS on that site, and does not add or open web apps.
- Every person sees the progress of the processes their apps report, an editor and a member included; an owner and an admin see every process of the site, with whose it is, and the site's own (what the framework runs, such as Today's plan) only they see. A process id is the reporter's own: nobody reports on, or learns of, another person's process by naming it. One account holds at most 20 live processes; past that the oldest is failed. Each person's launcher, chat suggestions and leisure chips list only the windows they can open.
- A site's member (`user:add --role=member`, a signed-in person who is not on the site's staff) opens Settings, to change their own password, and the progress of their own processes. A window opens for a member only when its payload implements `OsMemberSurfaceInterface`; one that says nothing stays closed to them, and Terminal, Updates, Queues, AI providers and Prompts never open for them. Every console surface declares who it is for (`OsStaffSurfaceInterface`, the content or operator marker, or the member one), and a test refuses one that declares neither.
- A site's console is one shared workspace: its chat history and memory are common to everyone admitted to it.
- A user of another site is shown the sign-in form.
- Every account changes its own password in Settings. One whose password an operator set (`user:password --must-change`) opens nothing else until it does.

A desktop install (`SEMITEXA_WINDOW_MODE=os`) asks for no sign-in unless `SEMITEXA_OS_AUTH=1`: the person at the machine opens the console and every route that asks for a sign-in. Only a request from this machine counts as them — a loopback address, or one `SEMITEXA_OS_DESKTOP_CLIENTS` lists (addresses or CIDR blocks, comma-separated): with the app in a container, the desktop's own browser arrives from the container network's gateway, which goes there. Any other client is asked to sign in, and the log says so once. A web install always asks; `SEMITEXA_OS_AUTH=0` is ignored there, with a warning in the log.

Calendar events the assistant made before 2026-10-27 have no owner, and Calendar shows a person only their own. On a desktop install with sign-in off, `bin/semitexa update` hands them to the person at the machine (data patch `semitexa/os:claim-desktop-calendar`); anywhere else nothing tells whose they were, and they stay unowned.

## What it provides

- The shell at `/os` and sign-in at `/os/login` (sign-out `/os/login/out`); the paths are configurable with `SEMITEXA_OS_SHELL_PATH`, `SEMITEXA_OS_LOGIN_PATH` and `SEMITEXA_OS_LOGOUT_PATH`.
- Built-in apps, each an assistant skill that opens a dialog: `Calendar`, `Notes`, `Terminal`, `Prompts` (browse and override the prompt catalog), `Settings`, `Updates`.
- `Users` for an owner (every site's accounts) or an admin (their own site's): a live grid, and each account's card in its own window, where its name, email, role and status are changed and a password-reset link is sent. A module adds its own grid column, card section or card button with `#[AsUsersExtension]`, without forking the app. Inside any OS window, a link to a record of an app (`/os/app/<app>?ref=<id>`) opens that record in its own child window.
- An owner signs in as a user from the user's card, with a reason and for a set time (15 minutes to 8 hours). The desktop goes on as that user, with their rights and on their site; a bar on every page says so, and its button goes back to the owner's own console. The account's password, sessions and own tokens cannot be touched meanwhile, and every change is recorded on the card under the owner's name. The user reads in their security activity that an owner signed in. When the time is up the desktop goes back by itself. To act on another site than the console's own, the console needs an address to come back to: `APP_URL` for the install's own, `TENANT_…_DOMAIN` for a site's.
- Where `semitexa/mcp` is installed and `MCP_ENDPOINT=on`, Settings makes access tokens for the site's `/mcp`: the account's own agent acts as the account. An owner signed in as a user makes one for their own agent, for 7, 30 or 90 days. It goes on working after the owner goes back; the user's card lists it with what it did, and any owner revokes it there. It also ends when that owner gets a new password or is disabled, and when the user is disabled or moved to another site. `SEMITEXA_OS_ACCESS_TOKENS=off` takes this out of Settings, for a site that gives tokens out some other way: no `/mcp` address, no form, and `POST /os/tokens` answers 403. A token that still works stays listed, to revoke, and `OsPersonalTokens` goes on working for the site's own code.
- `AI providers` for the server's owner alone: a provider's key goes in here instead of into `.env`. A connection (provider, address, models, key) is tried with the provider before it is stored, serves every site without one of its own, and is in use in every worker within two seconds. An answer under way ends on the connection it began with; the graph's background timer, which rests while no provider answers, goes on from the last turn it read once one is connected. The providers that `.env` names stand below the connections, with their models and whether each is asked now, and a button opens a new connection of the same kind; of their keys the window says only that one is empty. The key of a connection is kept encrypted with `APP_SECRET` and shown nowhere again, only that it is set, when and by whom; the owner's journal in Settings names each change. The assistant can open this window for the owner, as any app; no skill and no MCP tool reads or changes a connection. When the stored connections cannot be read, no model is asked, not the one of `.env` either; only a table that is not there counts as none, to a worker that has never seen it (an install before its first `orm:sync`). A key goes over `https://` anywhere, and over `http://` only to a loopback or private address or to a name that no public DNS has (one without a dot, `.localhost`, `.local`, `.internal`, `.lan`, `.test`). After a rotation of `APP_SECRET` the former one stays in `APP_SECRET_PREVIOUS` until `bin/semitexa system:doctor` (`os.model-keys`) names no key that needs it: each is stored anew when it is used, the platform's also when this window is opened. The same check says when a key does not open at all.
- A person picks the console's language in `Settings` or by asking the assistant (`set-locale`), among the languages of the site (`LOCALE_SUPPORTED`) that the console has words in; an owner acting as a user cannot change it for them. To someone whose language it has no words in, it speaks the site's `LOCALE_FALLBACK`, then English. This package has English and Ukrainian; a project adds a language with its own `os.*` pack. The desktop, `Settings` and the console's refusals speak it; the other built-in windows are still in English. The pages of signing in and up, where nobody is known yet, speak the language of their address (`/uk/os/login`), else the one chosen on the site before (the `locale` cookie, where the site keeps one), else the one the site found for the request, else the first the browser asks for that the console has; the mail of a sign-up is in the language of its page.
- A site that takes new accounts (`Settings`, with `PLATFORM_USER_VERIFY_URL` set) mails each a link. Opened within an hour in the browser the person signed up in, it confirms the account with one button and signs them in; later, or in any other, it asks for the password first.
- An app gives the shell its own look with a theme: a class with `#[AsOsTheme]` that implements `OsThemeInterface` and answers, for the site it is asked about, an `OsTheme` (or null to leave that site alone): a dark and a light `OsPalette` and, optionally, `OsTypefaces` with `.woff2` files of the module. Five colours are enough (`accent`, `page`, `panel`, `line`, `text`); the rest follow from them unless given. It reaches the desktop, the top bar, window frames and the sign-in pages. It holds values only, so what the top bar contains and where stays the same everywhere. A skin a person picks, or one the site shares, wins over it. The page inside a window is styled by `semitexa/theme`, not by this. Do not restyle the shell with a stylesheet or a copy of its template: its class names are not an API.
- Assistant skills for the environment itself, among them `design-skin` / `reset-skin`, `set-theme-mode`, `set-locale`, `rename-assistant`, `add-input-layout` / `remove-input-layout`, `remember` / `recall`, `attach-folder`, `calendar-create`, `os:status`, `os:updates`.
- A conversation history and a knowledge graph woven from it into `semitexa/weave` (a background timer; `OS_WEAVER=off` disables it).
- Tables `os_conversation_turn`, `os_conversation_owner_summary`, `os_process`, `os_model_connection`.
- Console commands: `os:design-skin`, `os:reset-skin`, `os:weave`.
- Settings: `SEMITEXA_WINDOW_MODE` (`web`, the default, or `os`), `SEMITEXA_OS_AUTH` (`1` turns sign-in on for a desktop install, `0` off; a web install always asks), `SEMITEXA_OS_DESKTOP_CLIENTS` (addresses besides loopback treated as the desktop's own browser), `SEMITEXA_OS_MEMBER_WRITES_PER_MINUTE` (writes a member may send to the console per minute, per account, 60 by default, `0` off; over it the answer is 429 and the action does not run; staff are not limited), `SEMITEXA_OS_LOCALE`, `SEMITEXA_OS_ACCESS_TOKENS` (`on`, the default, or `off`), `SEMITEXA_OS_ASSISTANT` (`on`, the default; `off` leaves a launcher of apps without the chat; `auto` is on once `.env` names a model provider or one is connected in `AI providers`).
- `resources/os-desktop/`: the optional native pieces for running the shell as a Linux desktop (window manager, local bridge, X session). See [its README](resources/os-desktop/README.md).

More apps ship as separate packages: `semitexa/files`, `semitexa/music`, `semitexa/tasks`, `semitexa/tictactoe`, `semitexa/webapps`, `semitexa/cms`.

## Documentation

Commands: https://semitexa.com/docs/reference/commands-os

## License

MIT, see [LICENSE](LICENSE).
