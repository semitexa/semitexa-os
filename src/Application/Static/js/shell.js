/*
 * Semitexa OS shell runtime.
 *
 * The whole desktop shell — Ambient (the chat, where it opens), Focus (search, the
 * apps and their windows) and Chill, intent bar, chat dock, launcher, weave graph, window
 * manager bridge — extracted verbatim from the former 1.6k-line inline <script> in
 * shell.html.twig so the browser can cache it (ETag via the static asset
 * handler) and tooling can lint/test it.
 *
 * Boot contract: shell.html.twig renders a <script type="application/json"
 * id="os-boot"> tag with the server-projected boot payload BEFORE this file's
 * deferred include; the IIFE reads it at startup. No Twig interpolation may
 * ever live in this file — everything server-side goes through #os-boot.
 */
    (function () {
        const boot = JSON.parse(document.getElementById('os-boot').textContent || '{}');
        if (!boot.assistantName) boot.assistantName = 'Solomiia'; // the name the user calls the assistant; the server spells it for the console language

        // i18n: server-resolved UI strings for the OS locale ride in on the
        // boot payload (#os-boot .strings); the inline English literal is the
        // fallback so a missing key/pack can never blank the UI.
        const STR = (boot.strings && typeof boot.strings === 'object') ? boot.strings : {};
        function t(key, fallback) { return typeof STR[key] === 'string' ? STR[key] : fallback; }
        // The whole sentence is the language's own: a name put between two halves of it stood in a wrong case.
        function named(sentence, name) { return sentence.split('{{name}}').join(name); }

        // ---------- window-hosting mode ----------
        // Two independent facts decide whether a Window-kind dialog is hosted
        // in-page (an iframe) or promoted to a REAL native window:
        //   1. the install PERMITS os mode  — SEMITEXA_WINDOW_MODE=os (boot.windowMode)
        //   2. this client IS the desktop    — ?desktop=1, the flag semitexa-wm
        //      launches the shell with (it keys off the title to keep the window
        //      frameless/fullscreen). A plain browser never has it.
        // Only when BOTH hold do we even consider promoting — and even then not
        // until the local bridge actually answers (probeBridge). Until proven,
        // S.windowMode stays 'web', so a browser hitting an os-mode install (or a
        // desktop whose bridge is down) degrades gracefully to iframes.
        const DESKTOP = new URLSearchParams(location.search).has('desktop');
        if (DESKTOP) document.title = 'SemitexaDesktop';
        const OS_PERMITTED = boot.windowMode === 'os' && DESKTOP;
        // Optional packages. The shell ships in semitexa/os; semitexa/webapps is
        // neither its dependency nor part of ultimate, so a normal install does
        // not serve /os/webapps. Asking the server once beats polling a route
        // that is not there and swallowing the 404 — which is what this did, and
        // is why the empty launcher still told people to add a site.
        const HAS = (boot.features && typeof boot.features === 'object') ? boot.features : {};
        const HAS_WEB_APPS = HAS.webApps === true;
        // SEMITEXA_OS_ASSISTANT=off: a shell of apps and clicks. No intent bar,
        // chat dock, suggestions, proactive poll or provider meter. Absent means on.
        const ASSISTANT = HAS.assistant !== false;
        // The OS opens in the chat; without the assistant, in Focus: a search box and the apps.
        const HOME = ASSISTANT ? 'ambient' : 'focus';
        // A desktop that has loaded itself again to speak another language goes on in the mode it was in: refreshPrefs()
        // keeps it, and render() forgets it. In the language it spoke before it was kept for nothing: one stayed at the
        // browser's question, and picked that language again.
        const kept = history.state;
        const LANDS = ASSISTANT && kept?.spoke !== boot.locale && ['focus', 'chill'].includes(kept?.mode) ? kept.mode : HOME;
        // Typing goes at once into the field of the screen one comes to; on a touch screen that would throw the keyboard up.
        const TYPES = (() => { try { return window.matchMedia('(pointer: fine)').matches; } catch (e) { return false; } })();
        // X-Ray is observability — loop internals, provider health, a live
        // trace. It is the operator's surface, and a content editor reading
        // "Planner over the SkillManifest" learns nothing except that this is
        // not for them.
        const IS_OPERATOR = HAS.operator === true;
        // A leisure chip is only worth offering if something can answer it.
        const hasSkill = (name) => (boot.skills || []).some(s => s.name === name);
        const BRIDGE = boot.bridgeUrl || 'http://127.0.0.1:8777';
        // The bridge requires a shared token on every side-effecting call
        // (blind cross-origin GETs fire regardless of CORS; the token is the
        // one thing a remote page can't obtain). /token only answers loopback
        // origins like this shell. Fetched once, then attached as a header.
        let bridgeTokenPromise = null;
        const bridgeToken = () => bridgeTokenPromise ??= fetch(BRIDGE + '/token', { signal: AbortSignal.timeout(5000) })
            // A 403 carries a parseable JSON error body — only r.ok separates
            // it from a real grant, so reject it into the catch below.
            .then(r => { if (!r.ok) throw new Error('token refused'); return r.json(); })
            .then(d => {
                if (typeof d?.token !== 'string' || !d.token) throw new Error('no token');
                return d.token;
            })
            // A failure (bridge not up yet, old bridge without /token,
            // refused) must not be cached forever — drop the memo so the
            // next call retries.
            .catch(() => { bridgeTokenPromise = null; return ''; });
        async function bridgeFetch(path, opts = {}) {
            const t = await bridgeToken();
            opts.headers = Object.assign({}, opts.headers, t ? { 'X-Bridge-Token': t } : {});
            return fetch(BRIDGE + path, opts);
        }
        const isOsMode = () => S.windowMode === 'os';
        const root = document.getElementById('root');
        const esc = (s) => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[c]));
        const ico = (n, w) => '<i data-lucide="' + n + '" style="width:' + (w||18) + 'px;height:' + (w||18) + 'px;stroke-width:1.5"></i>';
        // The date is words, so it is in the console's language: the way this browser writes it, where it knows how.
        const SPOKEN = document.documentElement.lang || 'en';
        const DATES = (navigator.languages || []).find((l) => l.toLowerCase().split('-')[0] === SPOKEN) || SPOKEN;
        const fmtDate = (d) => d.toLocaleDateString(DATES, { weekday: 'short', month: 'short', day: 'numeric' });
        // The hours are written as the browser writes them, unless it adds a word (AM): then as the console's language does, 15:04 in Ukrainian.
        const HOURS = { hour: '2-digit', minute: '2-digit' };
        const TIMES = /\p{L}/u.test(new Date().toLocaleTimeString([], HOURS)) ? DATES : [];
        const fmtTime = (d) => d.toLocaleTimeString(TIMES, HOURS);

        // The compact chat dock (Focus/Chill) remembers open/collapsed across reloads.
        const CHATDOCK = (() => { try { return localStorage.getItem('semitexa_os_chatdock') === 'open' ? 'open' : 'collapsed'; } catch (e) { return 'collapsed'; } })();
        const setChatDock = (v) => { S.chatDock = v; try { localStorage.setItem('semitexa_os_chatdock', v); } catch (e) {} };
        // Light/dark preference: 'auto' | 'dark' | 'light'. localStorage gives an
        // instant (no-flash) value on boot; the server (/os/preferences) reconciles.
        const THEMEMODE = (() => { try { const v = localStorage.getItem('semitexa_os_theme_mode'); return (v === 'dark' || v === 'light' || v === 'auto') ? v : 'auto'; } catch (e) { return 'auto'; } })();
        // Ambient sub-view: 'chat' (Планування — the intent conversation) or
        // 'workspace' (the 3D Weave force-graph). Persisted across reloads.
        const AMBVIEW = (() => { try { return localStorage.getItem('semitexa_os_ambient_view') === 'workspace' ? 'workspace' : 'chat'; } catch (e) { return 'chat'; } })();
        // Cursor for the proactive-message poll — the last-seen turn id, so the
        // assistant announces each unprompted message (e.g. a task auto-completed) once.
        let PROACTIVE_CURSOR = (() => { try { return localStorage.getItem('semitexa_os_proactive') || ''; } catch (e) { return ''; } })();
        const setProactiveCursor = (v) => { PROACTIVE_CURSOR = v; try { localStorage.setItem('semitexa_os_proactive', v); } catch (e) {} };
        // Input layouts: enabled layouts (with keymaps), active code, switch
        // hotkey — server-owned (chat skills mutate it), shape from
        // InputLayoutStore::state(). Normalise defensively so a missing/partial
        // boot payload still leaves a working pass-through layout.
        function normalizeInputLayouts(raw) {
            const d = (raw && typeof raw === 'object') ? raw : {};
            let layouts = Array.isArray(d.layouts) ? d.layouts.filter(l => l && l.code && l.keymap) : [];
            if (!layouts.length) layouts = [{ code: 'en', label: 'English', short: 'EN', keymap: { normal: {}, shift: {}, altgr: {} } }];
            const active = layouts.some(l => l.code === d.active) ? d.active : layouts[0].code;
            const hk = (d.hotkey && Array.isArray(d.hotkey.modifiers) && d.hotkey.modifiers.length) ? d.hotkey : { modifiers: ['alt', 'shift'], key: null };
            return { layouts, active, hotkey: { modifiers: hk.modifiers, key: hk.key || null }, hotkeyLabel: d.hotkey_label || 'Alt+Shift' };
        }

        const S = {
            _focusInput: TYPES && LANDS === 'ambient', _focusLauncher: TYPES && LANDS === 'focus',
            mode: LANDS, xray: false, themeMode: THEMEMODE, ambientView: AMBVIEW,
            run: null,            // { intent, stage, decision, skill, policy, reason, message, surfaces:[] }
            surfaces: [],
            units: [],            // real skills in flight for the current/last run: {name,status,busy,exit}
            log: [{ t: 'os:session · ready', tone: 'mute' }],
            cue: null, busy: false, dialogs: [], dialogsOpen: null, pos: {}, webApps: [],
            inputLayouts: normalizeInputLayouts(boot.inputLayouts), // see normalizeInputLayouts
            layoutMenu: false, // the topbar layout dropdown
            accountMenu: false, // that of the account
            signingOut: false,
            titles: {},           // windows named after the record they show: dialog id => name
            chillApps: {}, // remembered leisure apps: activity => skill (synced from /os/preferences)
            launchQuery: '',      // Focus launcher type-to-filter text
            windowMode: 'web', // resolved live: 'os' only once the bridge answers (see probeBridge)
            chatDock: CHATDOCK, // 'open' | 'collapsed' — the Focus/Chill side chat
            focusedId: null, proactiveUnseen: 0, // proactive messages arrived while the dock was collapsed
            processes: [], // the OS process registry (/os/process/list) — anything reporting work, any origin
            input: '', clock: new Date(), snapshot: null,
            history: [],          // persisted dialog transcript (both sides) shown as the Ambient chat
            queue: [],            // messages sent but not yet answered — shown instantly, processed one at a time
        };
        let sid = 1;
        // Set light/dark on <html> before the first paint (no flash), and react
        // live to OS colour-scheme changes while in auto.
        applyThemeMode();
        try { window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { if (S.themeMode === 'auto') applyThemeMode(); }); } catch (e) {}

        function blip(f) { try { const C = window.AudioContext||window.webkitAudioContext; if(!C) return; const a = blip._a||(blip._a=new C()); const o=a.createOscillator(),g=a.createGain(); o.type='sine'; o.frequency.value=f||660; o.connect(g); g.connect(a.destination); const t=a.currentTime; g.gain.setValueAtTime(.0001,t); g.gain.exponentialRampToValueAtTime(.05,t+.03); g.gain.exponentialRampToValueAtTime(.0001,t+.42); o.start(t); o.stop(t+.44);} catch(e){} }
        function log(t, tone) { S.log = [{ t, tone: tone||'mute' }, ...S.log].slice(0, 9); }
        function drawIcons() { let n=0; (function r(){ if(window.lucide&&window.lucide.createIcons) window.lucide.createIcons(); else if(n++<40) setTimeout(r,120); })(); }

        // ---------- light / dark mode ----------
        // Resolve the preference to a concrete 'light'|'dark'. 'auto' follows the OS
        // colour-scheme; where the environment expresses no dark preference (e.g. the
        // native desktop's bare chromium), fall back to time-of-day so day/night still
        // works. The whole shell themes off data-skin-mode + color-scheme on <html>.
        function resolveThemeMode(mode) {
            if (mode === 'light' || mode === 'dark') return mode;
            try { if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) return 'dark'; } catch (e) {}
            const h = new Date().getHours();
            return (h >= 19 || h < 7) ? 'dark' : 'light';
        }
        function applyThemeMode() {
            const eff = resolveThemeMode(S.themeMode);
            const el = document.documentElement;
            if (el.getAttribute('data-skin-mode') !== eff) el.setAttribute('data-skin-mode', eff);
            if (el.style.colorScheme !== eff) el.style.colorScheme = eff;
        }
        // Set + persist the preference (localStorage for instant boot, the server so
        // it survives / syncs and the chat command shares one source of truth).
        function setThemeMode(mode) {
            if (mode !== 'auto' && mode !== 'dark' && mode !== 'light') return;
            S.themeMode = mode;
            try { localStorage.setItem('semitexa_os_theme_mode', mode); } catch (e) {}
            applyThemeMode();
            post('/os/preferences', { theme_mode: mode });
        }

        // ---------- input layouts ----------
        // The active layout remaps physical keys (KeyboardEvent.code) to the
        // language's characters while typing in shell inputs — on the VM the
        // browser IS the desktop, so this is the OS's layout mechanism. Layouts
        // are enabled via chat ("додай німецьку розкладку"); switching is the
        // topbar badge (mouse) or the configurable hotkey (set-layout-hotkey).
        const activeLayout = () => S.inputLayouts.layouts.find(l => l.code === S.inputLayouts.active) || S.inputLayouts.layouts[0];
        function setInputLayout(code) {
            if (!S.inputLayouts.layouts.some(l => l.code === code) || code === S.inputLayouts.active) return;
            S.inputLayouts.active = code;
            post('/os/preferences', { input_layout: code });
        }
        function cycleInputLayout() {
            const ls = S.inputLayouts.layouts;
            if (ls.length < 2) return;
            const i = ls.findIndex(l => l.code === S.inputLayouts.active);
            setInputLayout(ls[(i + 1) % ls.length].code);
            blip(700);
            // Re-render only outside a text field: a re-render would steal focus
            // mid-typing. The badge is patched in place instead.
            const el = document.activeElement;
            const typing = el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable);
            if (typing) { const b = root.querySelector('.os-layoutbtn__code'); if (b) b.textContent = activeLayout().short; }
            else render();
        }
        // Does this keydown complete the switch hotkey? Modifier-only combos
        // (Alt+Shift) fire when the last modifier goes down; key combos
        // (Ctrl+Space) fire on the trigger key with exactly those modifiers.
        function isLayoutHotkey(e) {
            const hk = S.inputLayouts.hotkey;
            const want = { ctrl: hk.modifiers.indexOf('ctrl') !== -1, alt: hk.modifiers.indexOf('alt') !== -1, shift: hk.modifiers.indexOf('shift') !== -1, meta: hk.modifiers.indexOf('meta') !== -1 };
            const have = { ctrl: e.ctrlKey, alt: e.altKey, shift: e.shiftKey, meta: e.metaKey };
            if (hk.key) {
                if (e.code !== hk.key) return false;
                return want.ctrl === have.ctrl && want.alt === have.alt && want.shift === have.shift && want.meta === have.meta;
            }
            const MOD = { Control: 'ctrl', Alt: 'alt', Shift: 'shift', Meta: 'meta' };
            const pressed = MOD[e.key];
            if (!pressed || !want[pressed]) return false;
            return want.ctrl === have.ctrl && want.alt === have.alt && want.shift === have.shift && want.meta === have.meta;
        }
        // Remap a printable keydown through the active layout's keymap. Returns
        // the mapped character or null (pass through untouched).
        function mapKey(e) {
            const km = activeLayout().keymap;
            if (!km) return null;
            const altgr = (e.getModifierState && e.getModifierState('AltGraph')) || (e.altKey && !e.ctrlKey);
            let ch = null, letterBase = false;
            if (altgr) {
                ch = (km.altgr || {})[e.code] || null;
                if (ch && e.shiftKey) letterBase = true;
            } else if (e.ctrlKey || e.metaKey) {
                return null; // never eat shortcuts
            } else if (e.shiftKey) {
                ch = (km.shift || {})[e.code] || null;
                if (!ch) { ch = (km.normal || {})[e.code] || null; letterBase = !!ch; }
            } else {
                ch = (km.normal || {})[e.code] || null;
            }
            if (!ch) return null;
            // Case: shift uppercases a letter taken from a lower level; CapsLock
            // inverts letter case on top of that.
            let upper = letterBase;
            try { if (e.getModifierState && e.getModifierState('CapsLock') && ch.toLocaleLowerCase() !== ch.toLocaleUpperCase()) upper = !upper; } catch (err) {}
            return upper ? ch.toLocaleUpperCase() : ch;
        }
        // One global keydown does both jobs: switch on the hotkey, remap
        // printable keys while focus is in an editable field. Capture phase so
        // the remap wins before any scoped Enter/Escape handlers see the event
        // (those keys are never remapped, so they are unaffected).
        document.addEventListener('keydown', (e) => {
            if (isLayoutHotkey(e)) { e.preventDefault(); cycleInputLayout(); return; }
            const el = e.target;
            const editable = el && (((el.tagName === 'INPUT' && /^(text|search|url|email|password)?$/.test(el.type || 'text')) || el.tagName === 'TEXTAREA') || el.isContentEditable);
            if (!editable) return;
            const ch = mapKey(e);
            if (ch == null) return;
            e.preventDefault();
            if (el.isContentEditable) {
                try { document.execCommand('insertText', false, ch); } catch (err) {}
                return;
            }
            const s = el.selectionStart == null ? el.value.length : el.selectionStart;
            const en = el.selectionEnd == null ? s : el.selectionEnd;
            el.setRangeText(ch, s, en, 'end');
            el.dispatchEvent(new Event('input', { bubbles: true })); // setRangeText fires no input event
        }, true);
        // The topbar layout badge — hidden with a single layout, a dropdown of
        // enabled layouts when clicked (the mouse path to switching).
        function layoutSwitchHTML() {
            const ls = S.inputLayouts.layouts;
            if (ls.length < 2) return '';
            const cur = activeLayout();
            const items = ls.map(l => '<button class="os-layoutitem' + (l.code === cur.code ? ' active' : '') + '" data-act="set-layout" data-code="' + esc(l.code) + '">'
                + '<span class="os-layoutitem__code">' + esc(l.short) + '</span>' + esc(l.label)
                + (l.code === cur.code ? ico('check', 14) : '') + '</button>').join('');
            return '<div class="os-layoutswitch">'
                + '<button class="os-layoutbtn" data-act="layout-menu" title="' + t('switch_layout', 'Switch input layout') + ' · ' + esc(S.inputLayouts.hotkeyLabel) + '">'
                + ico('keyboard', 15) + '<span class="os-layoutbtn__code">' + esc(cur.short) + '</span></button>'
                + (S.layoutMenu
                    ? '<div class="os-layoutmenu">' + items
                        + '<div class="os-layoutmenu__hint">' + esc(S.inputLayouts.hotkeyLabel) + '</div></div>'
                    : '')
                + '</div>';
        }

        // ---------- screens ----------
        // A three-way light/dark switch: Light · Dark · Auto (follows the system).
        function themeSwitchHTML() {
            const opt = (m, icon, label) => '<button class="os-themebtn' + (S.themeMode === m ? ' active' : '') + '" data-act="theme-mode" data-mode="' + m + '" title="' + label + t('theme_suffix', ' theme') + '" aria-label="' + label + t('theme_suffix', ' theme') + '">' + ico(icon, 15) + '</button>';
            return '<div class="os-themeswitch">'
                + opt('light', 'sun', t('theme_light', 'Light'))
                + opt('dark', 'moon', t('theme_dark', 'Dark'))
                + opt('auto', 'monitor', t('theme_auto', 'Auto'))
                + '</div>';
        }
        // As whom one is signed in, and the way out of it.
        function accountHTML() {
            const who = boot.signedIn;
            if (!who) return '';
            return '<div class="os-accountswitch">'
                + '<button class="os-accountbtn" data-act="account-menu" aria-expanded="' + S.accountMenu + '" title="' + esc(who.as) + '" aria-label="' + esc(t('account', 'Account') + ': ' + who.as) + '">' + ico('user-round', 16) + '</button>'
                + (S.accountMenu
                    ? '<div class="os-layoutmenu os-accountmenu"><div class="os-accountmenu__who">' + t('signed_in_as', 'Signed in as') + '<b>' + esc(who.as) + '</b></div>'
                        + '<button class="os-layoutitem" data-act="sign-out" aria-disabled="' + S.signingOut + '">' + ico('log-out', 15) + t('sign_out', 'Sign out') + '</button></div>'
                    : '')
                + '</div>';
        }
        function closeAccountMenu() { if (S.accountMenu) { S.accountMenu = false; render(); } }
        function toggleAccountMenu(open) {
            S.accountMenu = open;
            render();
            // Not on "Sign out": an Enter held down on the button would press that next.
            root.querySelector('.os-accountbtn')?.focus();
        }
        // Left by a form, as one leaves a page: the browser asks about what a window has not saved. What a window saves by
        // itself goes first, since nobody takes it once the session has ended; a server that does not answer is not waited for.
        async function signOut() {
            if (S.signingOut) return;
            S.signingOut = true;
            render();
            const waits = [];
            wmLayer.querySelectorAll('iframe').forEach((f) => {
                try { f.contentDocument.dispatchEvent(new f.contentWindow.CustomEvent('os:leaving', { detail: { waits } })); } catch (err) { /* another origin (a web app) */ }
            });
            await Promise.race([Promise.allSettled(waits), new Promise((done) => { setTimeout(done, 5000); })]);
            const form = document.createElement('form');
            const token = document.createElement('input');
            form.method = 'post'; form.action = boot.signedIn.out; form.hidden = true;
            token.type = 'hidden'; token.name = '_csrf'; token.value = csrfToken();
            form.append(token);
            document.body.append(form);
            form.submit();
            form.remove();
            // The page is still here when the browser asked and the person stays. Not at once: a second press of a double
            // one would post again, and be refused, since the first has ended the session.
            setTimeout(() => { S.signingOut = false; render(); }, 2000);
        }
        function topbarHTML() {
            const modes = ASSISTANT ? ['ambient','focus','chill'] : [];
            const labels = { ambient: t('mode_ambient', 'Chat'), focus: t('mode_focus', 'Focus'), chill: t('mode_chill', 'Chill') };
            const btns = modes.map(m => '<button class="os-modebtn' + (S.mode===m?' active':'') + '" data-act="mode" data-mode="' + m + '">' + labels[m] + '</button>').join('');
            return '<header class="os-topbar">'
                + '<button class="os-topbar__clock" data-act="open-calendar" title="' + t('open_calendar', 'Open calendar') + '">'
                + '<span class="os-clock__ico">' + ico('calendar-days', 20) + '</span>'
                + '<span class="os-clock__text"><span class="os-clock__time">' + fmtTime(S.clock) + '</span>'
                + '<span class="os-clock__date">' + fmtDate(S.clock) + '</span></span>'
                + '</button>'
                + (modes.length ? '<div class="os-modeswitch">' + btns + '</div>' : '')
                + '<div class="os-topbar__right">' + layoutSwitchHTML() + themeSwitchHTML()
                + (IS_OPERATOR ? '<button class="os-xray-toggle' + (S.xray?' active':'') + '" data-act="xray" aria-pressed="' + (S.xray ? 'true' : 'false') + '" title="' + esc(t('xray_label', ' X-Ray').trim()) + '" aria-label="' + esc(t('xray_label', ' X-Ray').trim()) + '">' + ico('scan-eye',16) + '<span class="os-xray-toggle__label">' + esc(t('xray_label', ' X-Ray').trim()) + '</span></button>' : '')
                + accountHTML() + '</div></header>';
        }

        // "Good evening, Olena": the name only where the server gave one.
        function greeting() {
            const hh = new Date().getHours();
            const g = hh < 5 ? t('still_up', 'Still up') : hh < 12 ? t('good_morning', 'Good morning') : hh < 18 ? t('good_afternoon', 'Good afternoon') : t('good_evening', 'Good evening');
            return g + (boot.userName ? ', ' + esc(boot.userName) : '');
        }

        // ---------- ambient + loop ----------
        function stageCards() {
            const order = ['intent','plan','execute','observe'];
            const meta = {
                intent: { label: t('stage_intent', 'Intent'), sub: S.run ? '"' + S.run.intent + '"' : t('stage_intent_sub', 'voice / text') },
                plan:   { label: t('stage_plan', 'Plan'), sub: t('stage_plan_sub', 'Planner over the SkillManifest') },
                execute:{ label: t('stage_execute', 'Execute'), sub: t('stage_execute_sub', 'SkillExecutor · headless') },
                observe:{ label: t('stage_observe', 'Observe'), sub: t('stage_observe_sub', 'live state · surface on demand') },
            };
            const cur = S.run ? S.run.stage : null;
            const rank = { intent:0, plan:1, ask:1, refuse:1, confirm:1, execute:2, observe:3 };
            return order.map(k => {
                let cls = 'os-stagecard';
                const ck = rank[cur] != null ? rank[cur] : -1;
                const kk = rank[k];
                if (ck === kk) cls += ' active';
                else if (ck > kk) cls += ' done';
                return '<div class="' + cls + '"><div class="os-stagecard__key">' + k + '</div>'
                    + '<div class="os-stagecard__label">' + meta[k].label + '</div>'
                    + '<div class="os-stagecard__sub">' + esc(meta[k].sub) + '</div></div>';
            }).join('');
        }
        function decisionPill() {
            if (S.run.stage === 'unanswered') return ''; // the planner said nothing
            const d = S.run.decision || S.run.stage;
            const map = { answer:'answer', ask:'ask', refuse:'refuse', needs_confirmation:'skill', confirm:'skill', executed:'execute', execute:'execute', plan:'', skill:'skill', dialog_exists:'ask' };
            const cls = map[d] || '';
            const label = ({ plan: t('decision_planning', 'planning…'), ask: t('decision_ask', 'ask (clarify)'), refuse: t('decision_refuse', 'refuse (safety stop)'), needs_confirmation: t('decision_propose', 'propose_skill'), confirm: t('decision_propose', 'propose_skill'), answer: t('decision_answer', 'answer'), executed: t('decision_executed', 'executed'), execute: t('executing', 'executing…'), dialog_exists: t('decision_already_open', 'already open') })[d] || d;
            return '<div class="os-pill ' + cls + '"><span class="dot"></span>' + t('planner_arrow', 'planner → ') + esc(label) + '</div>';
        }
        function withWhat(given) {
            const rows = Object.entries(given || {}).map(([name, value]) => '<dt>' + esc(name) + '</dt><dd>' + esc(typeof value === 'string' ? value : JSON.stringify(value)) + '</dd>');
            return rows.length ? '<dl class="os-pipe__with">' + rows.join('') + '</dl>' : '';
        }
        function gateHTML() {
            const r = S.run; const st = r.stage;
            const atIt = r.why && heard('user') && !heard('assistant');
            const noAnswerCame = r.why ? t('no_answer', 'No answer came back.') + ' ' + r.why + (atIt ? ' ' + t('site_has_it', 'The site has the message and may still be at it.') : '') : '';
            if (st === 'unanswered') return '<div class="os-gate"><div class="os-ask"><div class="os-ask__q">' + esc(noAnswerCame) + '</div><div class="os-gate__actions" style="margin-top:16px"><button class="os-btn-go" data-act="send-again">' + ico('rotate-cw',16) + t('send_again', ' Send again') + '</button><button class="os-btn-sm" data-act="dismiss">' + t('remove', 'Remove') + '</button></div></div></div>';
            if (st === 'ask') return '<div class="os-gate"><div class="os-ask"><div class="os-ask__q">' + esc(r.message || t('could_you_clarify', 'Could you clarify that?')) + '</div><div style="margin-top:16px"><button class="os-btn-sm" data-act="dismiss">' + t('dismiss', 'Dismiss') + '</button></div></div></div>';
            if (st === 'refuse') return '<div class="os-gate"><div class="os-refuse"><div class="os-refuse__eyebrow">' + ico('shield-x') + t('safety_stop', ' safety stop') + '</div><div class="os-refuse__reason">' + esc(r.message || r.reason || t('action_refused', 'This action was refused.')) + '</div><div style="margin-top:16px"><button class="os-btn-sm" data-act="dismiss">' + t('understood', 'Understood') + '</button></div></div></div>';
            if (st === 'dialog_exists') return '<div class="os-gate"><div class="os-ask"><div class="os-ask__q">' + esc(r.message || ((r.skill || t('that_tool', 'That tool')) + t('already_open_suffix', ' is already open.'))) + '</div><div class="os-gate__actions" style="margin-top:16px"><button class="os-btn-go" data-act="dlg-switch" data-skill="' + esc(r.skill || '') + '">' + ico('arrow-right',16) + t('switch_to_open', ' Switch to the open one') + '</button><button class="os-btn-sm" data-act="dlg-open-another" data-skill="' + esc(r.skill || '') + '">' + t('open_another', 'Open another') + '</button><button class="os-btn-sm" data-act="dismiss">' + t('cancel', 'Cancel') + '</button></div></div></div>';
            if (st === 'confirm') {
                const isPipe = Array.isArray(r.pipeline) && r.pipeline.length > 1;
                // With what each is to be run: a yes is for these very values, so they are shown whole.
                const steps = isPipe ? r.pipeline : (r.skill ? [r] : []);
                const chips = steps.map((s, i) => '<div class="os-pipe__step"><span class="os-pipe__chip">' + (isPipe ? (i + 1) + '. ' : '') + esc(s.skill) + '</span>' + withWhat(s.arguments) + '</div>').join('');
                const heading = isPipe ? (t('pipeline_prefix', 'Pipeline · ') + r.pipeline.length + t('skills_suffix', ' skills')) : (r.skill || t('skill_label', 'Skill'));
                return '<div class="os-gate" style="max-width:720px"><div class="os-confirm">'
                    + '<div class="os-confirm__head"><div class="os-confirm__skill">' + esc(heading) + '</div>'
                    + '<div class="os-confirm__policy">' + esc(t('risk_prefix', 'risk · ') + (r.policy || 'medium')) + '</div></div>'
                    + '<div class="os-confirm__sum">' + esc(r.message || r.reason || t('run_this_skill', 'Run this skill?')) + '</div>'
                    + (chips ? '<div class="os-pipe">' + chips + '</div>' : '')
                    + (r.why ? '<div class="os-confirm__doubt">' + esc(r.taken ? r.why : noAnswerCame + ' ' + t('may_have_run', 'It is not known whether this has run: look before you approve it again.')) + '</div>' : '')
                    + '<div class="os-gate__actions">' + (r.taken ? '' : '<button class="os-btn-go" data-act="approve"' + (Date.now() - r.shown < UNREAD ? ' disabled' : '') + '>' + ico('check',17) + t('approve_run', ' Approve &amp; run') + '</button>')
                    + '<button class="os-btn-sm" data-act="dismiss">' + t('cancel', 'Cancel') + '</button></div></div></div>';
            }
            if (st === 'execute') {
                const u = S.units.map(x => '<div class="os-unit' + (x.busy?' busy':'') + '"><div class="os-unit__head">' + ico('box',20) + '<span class="os-unit__name">' + esc(x.name) + '</span><span class="os-unit__dot"></span></div><div class="os-unit__status">' + esc(x.status) + (x.exit != null && x.status !== 'running' ? ' · exit ' + x.exit : '') + '</div></div>').join('');
                return '<div class="os-units">' + (u || '<div class="os-unit"><div class="os-unit__status">' + t('executing', 'executing…') + '</div></div>') + '</div>';
            }
            return '';
        }
        function surfaceHTML(sf) {
            const head = (extra) => '<div class="os-surf-head">' + extra + '<span class="title">' + esc(sf.title) + '</span><span class="os-taxo">' + esc(sf.taxo) + '</span><button class="os-surf-close" data-act="close-surface" data-id="' + sf.id + '">' + ico('x',16) + '</button></div>';
            if (sf.kind === 'window') {
                return '<div class="os-surface"><div class="os-surf--window"><div class="bar"><span class="dots"><i style="background:#ff6b82"></i><i style="background:#f5c451"></i><i style="background:#37b7ff"></i></span><span class="wtitle">' + esc(sf.title) + '</span><span class="os-taxo">' + esc(sf.taxo) + '</span><button class="os-surf-close" data-act="close-surface" data-id="' + sf.id + '">' + ico('x',16) + '</button></div><div class="body"><pre>' + esc(sf.body) + '</pre>' + (sf.meta?'<div style="font-family:var(--font-mono);font-size:13px;color:#6f7d99;margin-top:12px">' + esc(sf.meta) + '</div>':'') + '</div></div></div>';
            }
            if (sf.kind === 'readout') {
                const rows = (sf.rows||[]).map(r => '<div class="os-readout-row"><span class="k">' + esc(r[0]) + '</span><span class="v">' + esc(r[1]) + '</span></div>').join('');
                return '<div class="os-surface"><div class="os-surf--readout">' + head(ico('activity')) + '<div class="os-readout-rows">' + rows + '</div></div></div>';
            }
            return '<div class="os-surface"><div class="os-surf--inline">' + head(ico('sparkles')) + '<div class="text">' + esc(sf.body) + '</div>' + (sf.meta?'<div class="meta">' + esc(sf.meta) + '</div>':'') + '</div></div>';
        }

        function ambientHTML() {
            let inner = '';
            const hasThread = ((S.history && S.history.length > 0) || (S.queue && S.queue.length > 0));
            if (!S.run && S.surfaces.length === 0 && !hasThread) {
                // Empty state — a warm greeting. Everything the user types (even
                // introducing themselves) then flows through the model.
                let greet, sub;
                if (boot.userName) {
                    greet = greeting() + '.';
                    sub = named(t('tell', 'Tell {{name}} what you want. A window opens only when it is needed.'), esc(boot.assistantName));
                } else {
                    greet = t('hi_im', 'Hi, I\'m ') + esc(boot.assistantName) + '.';
                    sub = t('what_can_i_do', 'What can I do for you?');
                }
                inner = '<div class="os-calm"><div class="os-calm__greet">' + greet + '</div><div class="os-calm__sub">' + sub + '</div></div>';
            } else {
                // The dialog transcript (persisted turns + queued messages) is the
                // thread; the thinking indicator or an interactive gate sits at the bottom.
                inner += conversationHTML(); // includes the "typing" row when busy
                if (!S.busy && S.run) {
                    // An interactive gate (confirm / already-open) awaiting the user.
                    inner += '<div class="os-decision">' + decisionPill() + gateHTML() + '</div>';
                }
                if (S.surfaces.length) inner += '<div class="os-surfaces">' + S.surfaces.map(surfaceHTML).join('') + '</div>';
            }
            // Two Ambient sub-views: 'chat' (Планування — the conversation) and
            // 'workspace' (the 3D Weave graph, rendered in the persistent
            // #weave-layer behind — see syncWorkspace). The toggle is the top row of
            // the intent bar (which stays live in both views), so chips never lie under it.
            const stage = (S.ambientView === 'workspace')
                ? '<div class="os-workspace-stage"></div><div class="os-weave-top">' + weaveHintHTML() + weaveAddHTML() + '</div>' + weaveCtrlsHTML()
                : '<div class="os-scroll" id="os-scroll">' + inner + '</div>';
            return stage + intentbarHTML();
        }

        // Планування (chat) ↔ Workspace (3D graph) switch under the chat.
        function ambientViewToggleHTML() {
            const v = S.ambientView || 'chat';
            const opt = (m, icon, label) => '<button class="os-ambview__btn' + (v === m ? ' active' : '') + '" data-act="ambient-view" data-view="' + m + '">' + ico(icon, 15) + '<span>' + label + '</span></button>';
            return '<div class="os-ambview">' + opt('chat', 'messages-square', t('view_planning', 'Планування')) + opt('workspace', 'orbit', t('view_workspace', 'Workspace')) + '</div>';
        }

        // A coach hint so it's obvious how to grow the graph. Stronger call to
        // action when the graph is just "you"; a quiet reminder once it has grown.
        function weaveHintHTML() {
            if (S.weaveFocus) {
                return '<div class="os-weave-hint os-weave-focuschip">' + ico('crosshair', 15)
                    + '<span>' + t('in_focus', 'In focus: ') + '<b>' + esc(S.weaveFocus.label) + '</b>' + t('its_local_world', ' — its local world.') + '</span>'
                    + '<button class="os-weave-focusx" data-act="weave-unfocus" title="' + t('back_to_everything', 'Back to everything') + '">' + ico('x', 14) + '</button></div>';
            }
            const n = S.weaveCount || 0;
            if (n <= 1) {
                return '<div class="os-weave-hint os-weave-hint--start">' + ico('mouse-pointer-click', 16)
                    + '<span>' + t('weave_hint_start', 'This is <b>you</b>. Press <b>Add element</b> to place your work, family and projects around you: each one links to you.') + '</span></div>';
            }
            return '<div class="os-weave-hint">' + ico('mouse-pointer-click', 15)
                + '<span>' + t('weave_hint_more', '<b>Add element</b> adds to your own node. Press another node to add to that one, or to edit it.') + '</span></div>';
        }
        // Adding has a button of its own, with its name on it: it needs no node pressed first.
        function weaveAddHTML() {
            return '<button class="os-btn-go os-weave-add" data-act="weave-add"' + (weaveAddTo() ? '' : ' disabled') + '>' + ico('plus', 17) + t('add_element', 'Add element') + '</button>';
        }
        // What a new element hangs on: the node that is picked (its popover is open, or the graph shows its world
        // alone), and when none is, the person's own. Nothing until the graph is here.
        function weaveAddTo() {
            const nodes = weaveGraph ? weaveGraph.graphData().nodes : [];
            return S.nodePop?.node || nodes.find((n) => (S.weaveFocus ? n.id === S.weaveFocus.id : n.self));
        }
        // Zoom / fit controls for the graph (wheel + drag also work). Magnifiers: a bare plus was taken for adding.
        function weaveCtrlsHTML() {
            const btn = (act, icon, label) => '<button class="os-weave-ctrl" data-act="' + act + '" title="' + label + '" aria-label="' + label + '">' + ico(icon, 17) + '</button>';
            return '<div class="os-weave-ctrls">'
                + btn('weave-zoom-in', 'zoom-in', t('zoom_in', 'Zoom in'))
                + btn('weave-zoom-out', 'zoom-out', t('zoom_out', 'Zoom out'))
                + btn('weave-fit', 'maximize', t('fit_to_view', 'Fit to view'))
                + '</div>';
        }

        // The contextual node popover (opened by openNodePop on node click).
        function nodePopHTML() {
            const p = S.nodePop;
            if (!p || !p.node) return '';
            const n = p.node;
            const kinds = ['project', 'person', 'topic', 'note', 'task', 'event', 'org', 'place', 'folder', 'file'];
            const opts = kinds.map(function (k) { return '<option value="' + k + '">' + t('kind_' + k, k) + '</option>'; }).join('');
            const dot = n.self ? cssVar('--accent', '#37b7ff') : kindColor(n.kind);
            return '<div class="os-nodepop__backdrop" id="nodepop-backdrop"><div class="os-nodepop" style="left:' + p.x + 'px;top:' + p.y + 'px">'
                + '<div class="os-nodepop__head">'
                + '<span class="os-nodepop__dot" style="background:' + dot + '"></span>'
                + '<span class="os-nodepop__title">' + esc(n.label) + (function () { const t = nodeNeighborSummary(n.id); return t ? '<span class="os-nodepop__sub">' + esc(t) + '</span>' : ''; })() + '</span>'
                + (n.site ? '' : '<button class="os-nodepop__ic" data-act="pop-edit" title="' + t('edit_details', 'Edit details') + '">' + ico('pencil', 15) + '</button>')
                + (n.self ? '' : '<button class="os-nodepop__ic" data-act="pop-focus" title="' + t('pop_focus_title', 'Focus: show only this node\u2019s world') + '">' + ico('crosshair', 15) + '</button>')
                + (n.self || n.site ? '' : '<button class="os-nodepop__ic" data-act="pop-remove" title="' + t('remove', 'Remove') + '">' + ico('trash-2', 15) + '</button>')
                + '</div>'
                + '<div class="os-nodepop__add">'
                + '<select id="pop-kind" class="os-nodepop__kind" title="' + t('type_label', 'Type') + '">' + opts + '</select>'
                + '<input id="pop-title" placeholder="' + t('add_connected_ph', 'Add connected…') + '" autocomplete="off">'
                + '<button class="os-nodepop__go" data-act="pop-add-save" title="' + t('add_enter', 'Add (Enter)') + '">' + ico('plus', 17) + '</button>'
                + '</div>'
                + '</div></div>';
        }

        // The Workspace node editor — a modal raised on node click. The self node
        // ("Я") gets a rich profile form; every other node just title + description.
        // "Add connected" grows the graph (a new node linked to this one).
        function nodeEditorHTML() {
            const e = S.nodeEditor;
            if (!e) return '';
            const field = (label, id, value, ph, type) => '<label class="os-nedit__field"><span>' + esc(label) + '</span><input id="' + id + '" type="' + (type || 'text') + '" value="' + esc(value || '') + '" placeholder="' + esc(ph || '') + '" autocomplete="off"></label>';
            const area = (label, id, value, ph) => '<label class="os-nedit__field"><span>' + esc(label) + '</span><textarea id="' + id + '" rows="3" placeholder="' + esc(ph || '') + '">' + esc(value || '') + '</textarea></label>';
            let title, body, footer;
            if (e.adding) {
                const kinds = ['project', 'person', 'topic', 'note', 'task', 'event', 'org', 'place', 'folder', 'file'];
                title = e.parent?.self ? t('add_to_you', 'Add to your own node') : t('add_to_prefix', 'Add to “') + ((e.parent || {}).label || '') + t('add_to_suffix', '”');
                body = '<label class="os-nedit__field"><span>' + t('type_label', 'Type') + '</span><select id="we-add-kind">' + kinds.map(k => '<option value="' + k + '">' + t('kind_' + k, k) + '</option>').join('') + '</select></label>'
                    + field(t('title_label', 'Title'), 'we-add-title', '', t('eg_project_person', 'e.g. a project, a person…'))
                    + area(t('description_label', 'Description'), 'we-add-desc', '', t('optional_ph', 'Optional'))
                    + '<p class="os-nedit__said" id="we-said" role="alert"></p>';
                footer = '<span style="flex:1"></span><button class="os-btn-sm" data-act="weave-cancel">' + t('cancel', 'Cancel') + '</button><button class="os-btn-go" data-act="weave-add-save">' + ico('plus', 16) + t('add', ' Add') + '</button>';
            } else if (e.node && e.node.self) {
                const p = e.node.props || {};
                title = t('you', 'You');
                const av = p.avatar ? '<div class="os-nedit__avatar"><img src="' + esc(p.avatar) + '" alt=""></div>' : '';
                body = av
                    + field(t('name_label', 'Name'), 'we-name', e.node.nameless ? '' : e.node.label, t('your_name', 'Your name'))
                    + field(t('avatar_url', 'Avatar URL'), 'we-avatar', p.avatar, 'https://…')
                    + field(t('role_label', 'Role'), 'we-role', p.role, t('what_you_do', 'What you do'))
                    + field(t('email_label', 'Email'), 'we-email', p.email, 'you@example.com', 'email')
                    + field(t('phone_label', 'Phone'), 'we-phone', p.phone, '')
                    + area(t('about_label', 'About'), 'we-about', p.about, t('few_words_about_you', 'A few words about you'));
                footer = '<button class="os-btn-add" data-act="weave-add-open">' + ico('plus', 15) + t('add_connected', ' Add connected') + '</button><span style="flex:1"></span><button class="os-btn-sm" data-act="weave-cancel">' + t('cancel', 'Cancel') + '</button><button class="os-btn-go" data-act="weave-save">' + ico('check', 16) + t('save', ' Save') + '</button>';
            } else if (e.node) {
                const p = e.node.props || {};
                title = e.node.kind ? t('kind_' + e.node.kind, e.node.kind) : t('node', 'Node');
                const isPath = (e.node.kind === 'folder' || e.node.kind === 'file');
                body = field(t('title_label', 'Title'), 'we-title', e.node.label, t('title_label', 'Title'))
                    + (isPath ? field(t('path_label', 'Path'), 'we-path', p.path, e.node.kind === 'folder' ? '/path/to/folder' : '/path/to/file.ext') : '')
                    + area(t('description_label', 'Description'), 'we-desc', p.description, t('what_is_this', 'What is this?'));
                footer = '<button class="os-btn-add" data-act="weave-add-open">' + ico('plus', 15) + t('add_connected', ' Add connected') + '</button><span style="flex:1"></span><button class="os-btn-sm" data-act="weave-cancel">' + t('cancel', 'Cancel') + '</button><button class="os-btn-go" data-act="weave-save">' + ico('check', 16) + t('save', ' Save') + '</button>';
            } else {
                return '';
            }
            const icon = e.adding ? 'plus-circle' : (e.node && e.node.self ? 'user' : 'circle-dot');
            return '<div class="os-nedit__backdrop" id="we-backdrop"><div class="os-nedit">'
                + '<div class="os-nedit__head">' + ico(icon, 18) + '<span class="os-nedit__title">' + esc(title) + '</span></div>'
                + '<div class="os-nedit__body">' + body + '</div>'
                + '<div class="os-nedit__foot">' + footer + '</div>'
                + '</div></div>';
        }

        // Honest long-wait feedback: a cold model (first request after a worker
        // restart) legitimately takes minutes. Instead of an unexplained spinner,
        // escalate a status line at 25s and 90s. Cleared when the reply lands.
        let busyHintTimers = [];
        function startBusyHints() {
            stopBusyHints();
            busyHintTimers = [
                setTimeout(() => { S.busyHint = t('still_thinking', 'Still thinking — this is slower than usual, the model may be warming up…'); render(); }, 25000),
                setTimeout(() => { S.busyHint = boot.assistantName + t('waking_up', ' is waking up: the first request after a restart warms the model and can take a few minutes. Not stuck — your message is queued and will be answered.'); render(); }, 90000),
            ];
        }
        function stopBusyHints() {
            busyHintTimers.forEach(clearTimeout);
            busyHintTimers = [];
            S.busyHint = null;
        }
        function intentbarHTML() {
            const trim = (t) => (t && t.length > 54) ? t.slice(0, 52) + '…' : (t || '');
            // Adaptive chips from /os/suggestions (history + time-of-day). Until
            // they load, fall back to a few skill summaries so the bar is never bare.
            const list = (S.suggestions && S.suggestions.length)
                ? S.suggestions.slice(0, 4)
                : (boot.skills || []).slice(0, 4).map(s => ({ text: s.summary || s.name, hint: '', source: 'skill' }));
            const sugg = list
                .map(s => '<button class="os-suggest-chip" data-act="suggest" data-text="' + esc(s.text) + '"' + (s.hint ? ' title="' + esc(s.hint) + '"' : '') + '>' + esc(trim(s.text)) + '</button>').join('');
            const busy = S.busy;
            // The input is NEVER disabled — you can keep sending while the OS is
            // still thinking; messages queue and each appears instantly.
            const placeholder = named(t('tell_ph', 'Tell {{name}} what you want…'), boot.assistantName);
            const idle = !((S.history && S.history.length) || (S.queue && S.queue.length) || S.run);
            return '<div class="os-intentbar">' + ambientViewToggleHTML()
                + (idle ? '<div class="os-suggest">' + sugg + '</div>' : '')
                + (busy && S.busyHint ? '<div class="os-busyhint">' + ico('loader-circle', 13) + '<span>' + esc(S.busyHint) + '</span></div>' : '')
                + '<div class="os-intentbar__field' + (busy ? ' is-busy' : '') + '"><span class="dot"></span>'
                + '<input id="intent-input" placeholder="' + esc(placeholder) + '" value="' + esc(S.input) + '" autocomplete="off">'
                + '<button class="os-intentbar__send" data-act="submit" aria-label="' + t('send', 'Send') + '">' + ico('arrow-up', 20) + '</button>'
                + '</div></div>';
        }

        // The compact side chat for Focus/Chill (Messenger-style). The full-screen
        // conversation lives only in Ambient; here it folds into a small dock that
        // collapses to a bubble. Reuses #intent-input so intent-first holds in every
        // zone and the existing submit / Enter / input handlers just work.
        function chatDockHTML() {
            if (S.chatDock === 'collapsed') {
                const badge = S.proactiveUnseen > 0 ? '<span class="os-chatdock-fab__badge">' + (S.proactiveUnseen > 9 ? '9+' : S.proactiveUnseen) + '</span>' : '';
                return '<button class="os-chatdock-fab" data-act="chatdock-toggle" title="' + t('chat_with', 'Chat with ') + esc(boot.assistantName) + '">' + ico('message-circle', 24) + badge + '</button>';
            }
            const hasThread = ((S.history && S.history.length) || (S.queue && S.queue.length) || S.run);
            const body = hasThread
                ? conversationHTML() + ((!S.busy && S.run) ? '<div class="os-decision">' + decisionPill() + gateHTML() + '</div>' : '')
                : '<div class="os-chatdock__empty">' + t('ask_prefix', 'Ask ') + esc(boot.assistantName) + t('dock_anything', ' anything — it keeps working while you stay here.') + '</div>';
            return '<div class="os-chatdock">'
                + '<div class="os-chatdock__bar"><span class="os-chatdock__title">' + ico('sparkles', 15) + ' ' + esc(boot.assistantName) + '</span>'
                + '<button class="os-chatdock__min" data-act="chatdock-toggle" title="' + t('collapse', 'Collapse') + '">' + ico('minus', 16) + '</button></div>'
                + '<div class="os-chatdock__body" id="os-dock-scroll">' + body + '</div>'
                + (S.busy && S.busyHint ? '<div class="os-busyhint os-busyhint--dock">' + ico('loader-circle', 12) + '<span>' + esc(S.busyHint) + '</span></div>' : '')
                + '<div class="os-chatdock__input"><input id="intent-input" placeholder="' + t('message_ph', 'Message ') + esc(boot.assistantName) + '…" value="' + esc(S.input) + '" autocomplete="off">'
                + '<button class="os-chatdock__send" data-act="submit" aria-label="' + t('send', 'Send') + '">' + ico('arrow-up', 18) + '</button></div>'
                + '</div>';
        }

        // Chill's "what's running" panel — the observability primitives (current run
        // + loop stage + units + recent activity) raised into a full at-rest view.
        // Phase 1 is built on what exists (the foreground intent loop); a backend
        // registry for background tasks (copies, downloads) is a later phase.
        function chillProcessesHTML() {
            // Phase 3: the OS process registry IS the source. Anything doing
            // work — PHP packages, iframe apps, the native VM bridge — reports
            // into /os/process/report; this panel just renders the registry
            // (/os/process/list) and knows nothing about the producers.
            const procs = S.processes || [];
            const running = procs.filter(p => p.status === 'running');
            const stalled = procs.filter(p => p.status === 'stalled');
            const recentDone = procs.filter(p => p.status === 'done' || p.status === 'failed').slice(0, 3);
            const loopRun = !!S.run || S.units.length > 0;   // the foreground intent loop is a process too
            const live = running.length > 0 || loopRun;

            const originIcon = { internal: 'cpu', external: 'app-window', native: 'monitor' };
            const procCard = (p) => {
                const pct = (p.progress === null || p.progress === undefined) ? null : p.progress;
                const isStalled = p.status === 'stalled';
                return '<div class="os-proc-task' + (isStalled ? ' stalled' : '') + '">'
                    + '<div class="os-proc-task__head">' + ico(originIcon[p.origin] || 'circle-dot', 17)
                    + '<span class="os-proc-task__title">' + esc(p.title) + '</span>'
                    + '<span class="os-proc-task__auto">' + esc(p.source) + '</span>'
                    + '<span class="os-proc-task__pct">' + (isStalled ? esc(p.status_label) : (pct === null ? '…' : pct + '%')) + '</span></div>'
                    + (isStalled
                        ? ''
                        : (pct === null
                            ? '<div class="os-proc-bar indet"><i></i></div>'
                            : '<div class="os-proc-bar"><i style="width:' + pct + '%"></i></div>'))
                    + (p.detail ? '<div class="os-proc-task__detail">' + esc(p.detail) + '</div>' : '')
                    + '</div>';
            };

            let inner = '';
            if (loopRun) inner += '<div class="os-chill-loop">' + stageCards() + '</div>';
            if (running.length || stalled.length) inner += '<div class="os-proc-list">' + running.concat(stalled).map(procCard).join('') + '</div>';
            if (recentDone.length) {
                inner += '<div class="os-proc-recent"><div class="os-proc-recent__h">' + t('recently_completed', 'Recently completed') + '</div>'
                    + recentDone.map(p => '<div class="os-proc-recent__row">' + ico(p.status === 'failed' ? 'x' : 'check', 14) + '<span>' + esc(p.title) + '</span></div>').join('') + '</div>';
            }
            if (inner === '') {
                // No real tasks and no live loop → Phase-1 fallback (durable trace / idle).
                const recent = ((S.snapshot && S.snapshot.recent) || []).slice().reverse().slice(0, 5);
                inner = recent.length
                    ? '<div class="os-chill-recent">' + recent.map(e => '<div class="os-chill-recent__row"><span class="os-chill-recent__k">' + esc(e.skill || e.intent || e.decision || t('activity', 'activity')) + '</span><span class="os-chill-recent__v">' + esc(e.decision || '') + '</span></div>').join('') + '</div>'
                    : '<div class="os-chill-proc__idle">' + ico('moon', 22) + '<div>' + t('all_quiet', 'All quiet.') + '</div><div class="os-chill-proc__hint">' + t('nothing_running_ask', 'Nothing running right now. Ask ') + esc(boot.assistantName) + t('to_run_something', ' to run something — automated tasks show their progress here.') + '</div></div>';
            }
            return '<div class="os-chill-proc">'
                + '<div class="os-chill-proc__eyebrow">' + ico('activity', 16) + t('processes_running', ' Processes · what\'s running') + (live ? ' <span class="os-chill-proc__live">' + t('live', 'live') + '</span>' : '') + '</div>'
                + inner + '</div>';
        }

        // Focus = the app zone. A search box sits on top; BELOW it two views the
        // launcher swaps between (filterLauncher, no re-render):
        //  • browse (default, empty query) — the familiar gradation: Running,
        //    Recently opened, Your apps, then the full All apps catalog.
        //  • results (while typing) — one flat grid filtered across every app.
        // Apps launch DIRECTLY here — not only via an Ambient intent — because
        // chat-only launching proved inconvenient for a plain "open X". Windows
        // live in the persistent #wm-layer (syncDialogs).
        // Focus: search, then every app this person has, always in the same place. What is
        // running is in the bar below (taskbarHTML), so the grid never moves under the hand.
        function focusHTML() {
            return '<div class="os-scroll os-scroll--home"><div class="os-focus-zone">'
                + '<h1 class="os-home__greet">' + greeting() + '</h1>'
                + launcherHTML()
                + '</div></div>';
        }

        // An app's tile: a large icon and its name. The tint is the app's own, one of six drawn
        // from the theme's accent (shell.css), so apps are told apart in any product's colours.
        const TINTS = 6;
        const tints = {};
        function tintOf(name) {
            const key = String(name || '');
            if (key in tints) return tints[key];
            let n = 0;
            for (const c of key) n = (n * 31 + c.codePointAt(0)) % 9973;
            return (tints[key] = n % TINTS);
        }
        // By its name, so it is the same on every visit; a tint more apps have already gives way to
        // the next one, so no colour takes over a full desktop.
        (() => {
            const taken = new Array(TINTS).fill(0);
            (boot.skills || []).filter(s => s.is_ui).forEach((s) => {
                let n = tintOf(s.name);
                while (taken[n] > Math.min(...taken)) n = (n + 1) % TINTS;
                taken[n]++; tints[s.name] = n;
            });
        })();
        const running = (skill) => (S.dialogs || []).some(d => d.skill === skill);
        function appTile(o) {
            return '<button class="os-appicon' + (running(o.skill) ? ' running' : '') + '" data-tint="' + tintOf(o.skill) + '" ' + o.attrs + ' title="' + esc(o.hint) + '">'
                + '<span class="os-appicon__sym">' + ico(o.icon, 38) + '</span>'
                + '<span class="os-appicon__label">' + esc(o.label) + '</span></button>';
        }
        function skillBtn(s) {
            return appTile({ skill: s.name, icon: s.icon || 'app-window', label: s.title || s.name, hint: s.summary || s.title || s.name,
                attrs: 'data-act="open-dialog" data-skill="' + esc(s.name) + '"' });
        }
        function webAppTile(a) {
            return '<div class="os-appicon-wrap">' + appTile({ skill: 'webapp:' + a.id, icon: a.icon || 'globe', label: a.name, hint: t('open_prefix', 'Open ') + a.name,
                attrs: 'data-act="open-webapp" data-id="' + esc(a.id) + '"' })
                + '<button class="os-appicon-x" data-act="remove-webapp" data-id="' + esc(a.id) + '" title="' + t('remove_prefix', 'Remove ') + esc(a.name) + '">' + ico('x', 14) + '</button></div>';
        }

        // The searchable launcher: the search box, then every app or what matches.
        function launcherHTML() {
            const q = (S.launchQuery || '').trim().toLowerCase();
            const skills = (boot.skills || []).filter(s => s.is_ui);
            const apps = S.webApps || [];

            // The invitation to add a site is only true where the install can.
            const emptyLauncher = HAS_WEB_APPS && ASSISTANT
                ? t('no_apps_yet_ask', 'No apps yet. Ask ') + esc(boot.assistantName) + t('to_open_site', ' to open a site to add one.')
                : t('no_apps_installed', 'No apps are installed on this system.');
            let browse = skills.length
                ? '<div class="os-iconrow">' + skills.map(skillBtn).join('') + '</div>'
                : '<div class="os-launcher-empty">' + ico('layout-grid', 20) + ' <span>' + emptyLauncher + '</span></div>';
            if (apps.length) browse += '<h2 class="os-home__h">' + t('your_apps', 'Your apps') + '</h2><div class="os-iconrow">' + apps.map(webAppTile).join('') + '</div>'
                + (HAS_WEB_APPS && ASSISTANT ? '<div class="os-home__hint">' + t('ask_open_prefix', 'Ask ') + esc(boot.assistantName) + t('open_any_site', ' to “open …” any site to add one.') + '</div>' : '');

            const tile = (name, about, inner) => '<div class="os-launch-tile" data-name="' + esc(name.toLowerCase()) + '" data-about="' + esc(about.toLowerCase()) + '">' + inner + '</div>';
            const resultTiles = skills.map(s => tile([s.title, s.name].filter(Boolean).join(' '), s.summary || '', skillBtn(s)))
                .concat(apps.map(a => tile(a.name, a.host || '', webAppTile(a)))).join('');

            return '<div class="os-launcher">'
                + '<div class="os-launcher__bar"><span class="os-launcher__ico">' + ico('search', 20) + '</span>'
                + '<input id="launcher-input" placeholder="' + (ASSISTANT ? t('search_or_ask', 'Search apps or ask ') + esc(boot.assistantName) + '…' : t('search_apps', 'Search apps…')) + '" value="' + esc(S.launchQuery || '') + '" autocomplete="off" spellcheck="false" aria-label="' + t('search_apps', 'Search apps…') + '">'
                + '<button class="os-launcher__clear" data-act="launcher-clear" title="' + t('clear', 'Clear') + '" style="' + (q ? '' : 'display:none') + '">' + ico('x', 18) + '</button>'
                + '</div>'
                + '<div class="os-launcher-default"' + (q ? ' hidden' : '') + '>' + browse + '</div>'
                + '<div class="os-launcher-results"' + (q ? '' : ' hidden') + '>'
                + '<div class="os-iconrow os-launcher-grid">' + resultTiles + '</div>'
                + '<div class="os-launcher-empty" hidden>' + ico('search-x', 20) + ' <span>' + t('no_apps_match_prefix', 'No apps match “') + '<b class="q"></b>' + t('no_apps_match_suffix', '”.') + '</span>'
                + (ASSISTANT ? '<button class="os-btn-primary" data-act="launcher-ask">' + ico('sparkles', 16) + ' ' + t('ask_prefix', 'Ask ') + esc(boot.assistantName) + '</button>' : '')
                + '</div></div></div>';
        }

        // The open windows, minimized ones too, in a bar under the desktop: none is ever lost
        // behind another. The folded chat sits at its end, where it covers no window.
        const windowsShown = () => S.mode === 'focus' || S.mode === 'chill';
        const hasTaskbar = () => windowsShown() && (S.dialogs || []).length > 0;
        function taskbarHTML() {
            if (!hasTaskbar()) return '';
            return '<nav class="os-taskbar" aria-label="' + t('open_windows', 'Open windows') + '"><div class="os-taskbar__list">'
                + S.dialogs.map(d => '<button class="os-task' + (d.state === 'minimized' ? ' min' : '') + (d.id === S.focusedId && d.state !== 'minimized' ? ' active' : '') + '" data-tint="' + tintOf(d.skill) + '" data-act="task-click" data-id="' + esc(d.id) + '" title="' + esc(titleOf(d)) + (d.state === 'minimized' ? t('minimized_suffix', ' (minimized)') : '') + '">'
                    + ico(d.icon || 'app-window', 18) + '<span>' + esc(titleOf(d)) + '</span></button>').join('')
                + '</div>' + (ASSISTANT && S.chatDock === 'collapsed' ? chatDockHTML() : '') + '</nav>';
        }
        // A window is called what its tile is called; one named after its record keeps that name.
        function titleOf(d) {
            if (S.titles[d.id]) return S.titles[d.id];
            const s = (boot.skills || []).find(x => x.name === d.skill);
            return s && s.title && (d.title === d.skill || !d.title) ? s.title : d.title;
        }

        // Chill = the leisure zone. Instead of a mock, the assistant asks what you feel
        // like and everything routes through the LLM (run-skill / intent bar →
        // /os/intent), so the planner catches context ("something relaxing" →
        // music, "let's play" → the game). Leisure UI-skills open as dialogs.
        // Chill = the "at rest, watch everything" zone: a live panel of what's
        // running (chillProcessesHTML) + leisure launchers (media / video / games).
        // The conversation is NOT inline here — it lives in the compact chat dock,
        // so you can watch a video or a process and still talk to her. Leisure
        // chips route through the LLM (run-skill → /os/intent); apps open as windows.
        function chillHTML() {
            const name = boot.userName ? (', ' + esc(boot.userName)) : '';
            // A chip with a REMEMBERED app (data-chill in S.chillApps) opens it
            // directly — no planner round-trip. First use (or after "change the
            // music app") routes through the LLM and the opened app sticks.
            const chip = (icon, label, text, activity) => '<button class="os-chill-chip" data-act="run-skill" data-text="' + esc(text) + '"'
                + (activity ? ' data-chill="' + activity + '"' : '') + '>' + ico(icon, 18) + '<span>' + esc(label) + '</span></button>';
            // Derived from what this install has. Four were hardcoded, and on an
            // install without semitexa/tictactoe, semitexa/music or
            // semitexa/webapps three of them opened nothing — the chip is the
            // promise, and a promise nothing can keep is worse than a shorter
            // list.
            const offered = [];
            if (hasSkill('tic-tac-toe')) offered.push(chip('gamepad-2', t('tictactoe_with', 'Tic-tac-toe with ') + boot.assistantName, "Let's play tic-tac-toe", 'game'));
            if (hasSkill('music')) offered.push(chip('music', t('music_label', 'Music'), 'Put on some relaxing music', 'music'));
            if (HAS_WEB_APPS) offered.push(chip('youtube', 'YouTube', 'Open YouTube to watch something', 'video'));
            // "Surprise me" asks the assistant for a leisure app; with none
            // installed there is nothing for it to surprise anyone with, so it
            // rides along with the others rather than standing alone.
            if (offered.length) offered.push(chip('dices', t('surprise_me', 'Surprise me'), 'Surprise me with something fun to do'));

            const leisure = offered.length
                ? '<div class="os-chill-leisure">'
                    + '<div class="os-chill-hero__greet">' + t('in_the_mood', 'In the mood for something') + name + '?</div>'
                    + '<div class="os-chill-hero__sub">' + t('watch_play_relax', 'Watch, play, or just relax — pick something, or ask ') + esc(boot.assistantName) + t('in_the_chat', ' in the chat.') + '</div>'
                    + '<div class="os-chill-chips">' + offered.join('') + '</div></div>'
                : '';
            const inner = chillProcessesHTML() + leisure;
            return '<div class="os-scroll" id="os-scroll"><div class="os-chill">' + inner + '</div></div>';
        }

        function xrayHTML() {
            // Never rendered for a content editor: the toggle is hidden for
            // them, and a hidden toggle is not a gate — the panel refuses too.
            if (!IS_OPERATOR) return '';
            const unit = (name, status, busy) => '<div class="os-unit' + (busy?' busy':'') + '"><div class="os-unit__head">' + ico('box',19) + '<span class="os-unit__name">' + esc(name) + '</span><span class="os-unit__dot"></span></div><div class="os-unit__status">' + esc(status) + '</div></div>';
            let units;
            if (S.units.length) {
                units = S.units.map(u => unit(u.name, u.status + (u.exit != null && u.status !== 'running' ? ' · exit ' + u.exit : ''), u.busy)).join('');
            } else {
                const recent = ((S.snapshot && S.snapshot.recent) || []).slice().reverse().slice(0, 4);
                units = recent.length
                    ? recent.map(e => unit(e.skill || e.intent || e.decision, e.decision, false)).join('')
                    : '<div class="os-xray__hint">' + t('no_activity_yet', 'No activity yet.') + '</div>';
            }
            const sessionCount = (S.snapshot && S.snapshot.count) || 0;
            const tr = S.log.map(e => '<div class="os-trace-line ' + (e.tone||'') + '">' + esc(e.t) + '</div>').join('');
            return '<aside class="os-xray"><div class="os-xray__eyebrow">' + ico('scan-eye',16) + t('xray_observability', ' X-Ray · observability') + '</div>'
                + '<div class="os-xray__hint">' + (S.units.length ? t('skills_in_flight', 'Skills in flight, live.') : t('recent_loop_activity', 'Recent loop activity (durable session).')) + '</div>'
                + '<div class="os-xray__units">' + units + '</div>'
                + '<div class="os-xray__meters">' + (ASSISTANT ? '<div class="os-meter"><div class="os-meter__k">' + t('provider_label', 'PROVIDER ') + (boot.providerHealthy? t('provider_up', '· up') : t('provider_down', '· down')) + '</div><div class="os-meter__v accent" style="font-size:14px">' + esc(boot.providerModel) + (boot.providerLocal ? '<br>' + t('on_this_machine', 'on this machine') : '') + '</div></div>' : '') + '<div class="os-meter"><div class="os-meter__k">' + t('session_label', 'SESSION') + '</div><div class="os-meter__v plain">' + sessionCount + ' <span style="font-size:11px;color:#6f7d99">' + t('actions_word', 'actions') + '</span></div></div></div>'
                + '<div class="os-xray__trace-h">os:trace · live</div><div class="os-xray__trace">' + tr + '</div></aside>';
        }

        function cueHTML() {
            if (!S.cue) return '';
            return '<div class="os-cue"><div class="os-cue__head">' + ico('volume-2') + '<span class="os-cue__title">' + esc(S.cue.title) + '</span></div><div class="os-cue__body">' + esc(S.cue.body) + '</div></div>';
        }

        // ---------- Ambient Workspace: 2D Weave force-graph ----------
        // The graph (canvas + physics) is stateful, so it lives in the persistent
        // #weave-layer (sibling of #root, never wiped by render) and is created
        // once — same discipline as #wm-layer for dialog windows. 2D canvas (not
        // WebGL): lower cognitive load, cleaner, and no GPU dependency.
        const weaveLayer = document.getElementById('weave-layer');
        let weaveGraph = null;
        let weaveLoaded = false;

        function kindColor(kind) {
            const map = {
                project: '#37b7ff', person: '#34d399', topic: '#a78bfa', note: '#60a5fa',
                task: '#fbbf24', event: '#22d3ee', app: '#f472b6', file: '#94a3b8',
                folder: '#eab308', place: '#f59e0b', org: '#818cf8', thread: '#cbd5e1',
                // A managed site and its structure. Distinct hues on purpose:
                // on the museum's map a page and a collection are opened by
                // different gestures, and telling them apart at a glance is the
                // point of drawing the thing at all.
                site: '#2dd4bf', page: '#7dd3fc', collection: '#c084fc',
            };
            return map[kind] || '#94a3b8';
        }
        // Real per-kind icons on the graph nodes: reuse the shell's Lucide set —
        // rasterise each glyph (white) to a cached <img> once, then draw it on the
        // node's coloured disc in nodeCanvasObject. No new dependency.
        const KIND_ICON = {
            project: 'briefcase', person: 'user', org: 'building-2', topic: 'hash',
            note: 'sticky-note', task: 'list-checks', event: 'calendar', place: 'map-pin',
            folder: 'folder', file: 'file-text', app: 'layout-grid', thread: 'message-square',
            site: 'globe', page: 'file-text', collection: 'layers',
        };
        const _iconCache = {};
        function preloadNodeIcons() {
            if (!(window.lucide && window.lucide.createIcons)) { setTimeout(preloadNodeIcons, 200); return; }
            const names = Object.values(KIND_ICON).concat(['user-round', 'circle-dot']);
            const holder = document.createElement('div');
            holder.style.cssText = 'position:absolute;left:-9999px;top:-9999px;';
            holder.innerHTML = names.map(function (n) { return '<span data-k="' + n + '"><i data-lucide="' + n + '"></i></span>'; }).join('');
            document.body.appendChild(holder);
            window.lucide.createIcons();
            names.forEach(function (n) {
                const svg = holder.querySelector('[data-k="' + n + '"] svg');
                if (!svg) { _iconCache[n] = null; return; }
                svg.setAttribute('stroke', '#ffffff');
                const img = new Image();
                img.onload = function () { try { if (weaveGraph) weaveGraph.nodeRelSize(weaveGraph.nodeRelSize()); } catch (e) {} };
                img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(svg));
                _iconCache[n] = img;
            });
            document.body.removeChild(holder);
        }
        function nodeIcon(kind, isSelf) {
            return _iconCache[isSelf ? 'user-round' : (KIND_ICON[kind] || 'circle-dot')] || null;
        }
        function cssVar(name, fallback) {
            try { return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback; } catch (e) { return fallback; }
        }
        function weaveResize() {
            if (weaveGraph) weaveGraph.width(weaveLayer.clientWidth).height(weaveLayer.clientHeight);
        }
        function centerWeaveNode(n) {
            if (!weaveGraph || !n) return;
            weaveGraph.centerAt(n.x, n.y, 600);
        }
        // Zoom the 2D graph (factor < 1 = out, > 1 = in); drives the +/- buttons.
        function weaveZoom(factor) {
            if (!weaveGraph) return;
            weaveGraph.zoom(weaveGraph.zoom() * factor, 250);
        }
        // The whole graph in view, but never closer than it opens: fitted to the
        // screen, a graph of one node was a disc as tall as the window.
        function weaveFit(ms, pad) {
            const b = weaveGraph && weaveGraph.getGraphBbox();
            if (!b) return;
            const k = Math.min(4, (weaveGraph.width() - 2 * pad) / Math.max(1, b.x[1] - b.x[0]), (weaveGraph.height() - 2 * pad) / Math.max(1, b.y[1] - b.y[0]));
            weaveGraph.centerAt((b.x[0] + b.x[1]) / 2, (b.y[0] + b.y[1]) / 2, ms);
            weaveGraph.zoom(Math.max(0.01, k), ms);
        }
        function initWeaveGraph() {
            if (weaveGraph || !window.ForceGraph) return;
            const accent = cssVar('--accent', '#37b7ff');
            const textColor = cssVar('--os-text', '#eaf2ff');
            weaveGraph = ForceGraph()(weaveLayer)
                .backgroundColor('rgba(0,0,0,0)')          // let the shell's --os-bg show through
                .nodeRelSize(5)
                .nodeVal(function (n) { return n.self ? 7 : (n.kind === 'project' ? 4.5 : 2); }) // projects = gravitational centres
                .nodeColor(function (n) { return n.self ? accent : kindColor(n.kind); })
                .nodeLabel(function (n) { return t('kind_' + n.kind, n.kind); }) // hover tooltip = kind (title is drawn below)
                .nodeCanvasObjectMode(function () { return 'after'; })
                .nodeCanvasObject(function (n, ctx, scale) {
                    const r = Math.sqrt(n.self ? 7 : 2) * 5;
                    // real per-kind icon (white) on the coloured disc
                    const img = nodeIcon(n.kind, n.self);
                    if (img && img.complete && img.naturalWidth) {
                        const s = r * 1.15;
                        ctx.drawImage(img, n.x - s / 2, n.y - s / 2, s, s);
                    }
                    // title label below the node
                    const label = n.label || '';
                    if (label) {
                        const fontSize = Math.max(12 / scale, 2);
                        ctx.font = fontSize + 'px "IBM Plex Sans", system-ui, sans-serif';
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'top';
                        ctx.fillStyle = n.self ? accent : textColor;
                        ctx.fillText(label, n.x, n.y + r + 2 / scale);
                    }
                })
                .linkColor(function () { return 'rgba(148,163,184,0.4)'; })
                .linkWidth(1)
                .linkDirectionalArrowLength(3.5)
                .linkDirectionalArrowRelPos(1)
                .linkDirectionalArrowColor(function () { return 'rgba(148,163,184,0.55)'; })
                .cooldownTicks(120)
                .onNodeClick(function (n, e) {
                    if ((n.kind === 'folder' || n.kind === 'file') && n.props && n.props.path) {
                        openWeaveFolder(n); // terminal node → open the in-OS Files manager here
                    } else if (n.props && n.props.ref && (n.props.opens === 'editor' || n.props.opens === 'grid')) {
                        openContentSurface(n); // a place on a site's map → its content
                    } else {
                        openNodePop(n, e);
                    }
                })
                .onEngineStop(function () { weaveFit(400, 60); });
            // Spread the layout so it reads as a constellation, not a clump.
            try { weaveGraph.d3Force('charge').strength(-320); } catch (e) {}
            try { weaveGraph.d3Force('link').distance(95); } catch (e) {}
            preloadNodeIcons();
            weaveResize();
            window.addEventListener('resize', weaveResize);
        }
        // Click a node → open its editor. The self node ("Я") gets a rich profile
        // form; every other node a simple title + description. Also frames it.
        function openNodeEditor(n) {
            S.nodeEditor = { node: n, adding: false };
            render();
        }
        // Click a node → a compact contextual popover at the cursor: a focused
        // "add connected" field (growing is the primary act) + edit/remove. Fast
        // tap→type→Enter loop; the full editor is one click away (pencil).
        // One-line info scent for the popover: "3 person · 1 folder · 2 topic".
        function nodeNeighborSummary(id) {
            if (!weaveGraph) return '';
            const counts = {};
            (weaveGraph.graphData().links || []).forEach(function (l) {
                const s2 = l.source && l.source.id ? l.source.id : l.source;
                const t2 = l.target && l.target.id ? l.target.id : l.target;
                if (s2 !== id && t2 !== id) return;
                const other = s2 === id ? l.target : l.source;
                const k = other && other.kind ? other.kind : null;
                if (k) counts[k] = (counts[k] || 0) + 1;
            });
            return Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; })
                .slice(0, 3).map(function (k) { return t('kind_' + k, k) + ': ' + counts[k]; }).join(' · ');
        }
        function openNodePop(n, e) {
            const w = 300;
            const cx = (e && e.clientX) || (window.innerWidth / 2);
            const cy = (e && e.clientY) || (window.innerHeight / 2);
            S.nodePop = {
                node: n,
                x: Math.max(12, Math.min(cx - 20, window.innerWidth - w - 16)),
                y: Math.max(70, Math.min(cy + 14, window.innerHeight - 170)),
            };
            S._popFocus = true;
            render();
        }
        async function popAdd() {
            const p = S.nodePop; if (!p || !p.node) return;
            const val = function (id) { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
            const title = val('pop-title'); if (title === '') return;
            await post('/os/weave/node/add', { parentId: p.node.id, kind: val('pop-kind'), title: title, relation: 'part_of' });
            S._popFocus = true;                 // keep the popover open for rapid adding
            loadWeaveGraph(true);
        }
        async function popRemove() {
            const p = S.nodePop; if (!p || !p.node) return;
            await post('/os/weave/node/remove', { id: p.node.id });
            S.nodePop = null; render(); loadWeaveGraph(true);
        }
        // A folder/file node is a terminal point → clicking it opens the in-OS
        // Files manager at that location (as a Focus dialog). The Files app then
        // browses the real files (via the bridge) and can hand a code project to
        // an editor. A file node opens its containing folder.
        async function openWeaveFolder(node) {
            let path = node && node.props && node.props.path;
            if (!path) { openNodePop(node); return; }
            if (node.kind === 'file') { path = path.replace(/\/[^\/]*$/, '') || path; }
            S.nodePop = null;
            await post('/os/dialog/open', { skill: 'Files', path: path });
            S.mode = 'focus';
            fetchDialogs().then(render);
        }
        // A place on a site's map opens its content rather than the node
        // popover: what someone wants from "Контакти" is the page's text, and
        // from "Події" the list of them — not the graph node's title. The route
        // decides which of the two, because the node already says.
        async function openContentSurface(node) {
            const ref = node && node.props && node.props.ref;
            if (!ref) { openNodePop(node); return; }
            S.nodePop = null;
            await post('/os/dialog/open', { skill: 'Content', ref: ref });
            S.mode = 'focus';
            fetchDialogs().then(render);
        }
        async function weaveSaveNode() {
            const e = S.nodeEditor; if (!e || e.adding || !e.node) return;
            const n = e.node;
            const val = function (id) { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
            let title, props;
            if (n.self) {
                title = val('we-name');
                props = { avatar: val('we-avatar'), role: val('we-role'), email: val('we-email'), phone: val('we-phone'), about: val('we-about') };
            } else {
                title = val('we-title');
                props = { description: val('we-desc') };
                if (document.getElementById('we-path')) { props.path = val('we-path'); } // file/folder location
            }
            await post('/os/weave/node/save', { id: n.id, title: title, propsJson: JSON.stringify(props) });
            S.nodeEditor = null; render(); loadWeaveGraph(true);
            refreshPrefs();
        }
        async function weaveAddNode() {
            const e = S.nodeEditor; if (!e || !e.adding || !e.parent || e.sent) return;
            const val = function (id) { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
            const title = val('we-add-title'); if (title === '') { document.getElementById('we-add-title')?.focus(); return; }
            e.sent = true; // pressed twice it is one element
            const { unanswered } = await post('/os/weave/node/add', { parentId: e.parent.id, kind: val('we-add-kind'), title: title, description: val('we-add-desc'), relation: 'part_of' });
            e.sent = false;
            if (S.nodeEditor === e) {
                // What was typed stays when it could not be added, and the reason stands under it.
                if (unanswered) { document.getElementById('we-said').textContent = unanswered; return; }
                S.nodeEditor = null; render();
            }
            loadWeaveGraph(true);
        }
        let weaveAsked = 0, weaveDrawn = 0; // requests for the graph: how many there were, and whose answer is on screen
        async function loadWeaveGraph(force) {
            if (!weaveGraph || (weaveLoaded && !force)) return;
            // Contextual (ego) view: when focused, ask only for the local world.
            // A pending focusQuery (intent path) resolves server-side and comes
            // back as d.focus — one matcher for the skill, the feed and the UI.
            const world = () => S.weaveFocusQuery
                ? '&focusQuery=' + encodeURIComponent(S.weaveFocusQuery) + '&depth=1'
                : (S.weaveFocus ? '&focus=' + encodeURIComponent(S.weaveFocus.id) + '&depth=1' : '');
            const asked = ++weaveAsked, focusQ = world();
            try {
                const r = await read('/os/weave/graph?t=' + Date.now() + focusQ);
                if (!r.ok) return; // what is on screen stays, and is asked for again
                const d = await r.json();
                // Older than what is on screen, or about another world than the one looked at by now.
                if (asked < weaveDrawn || focusQ !== world()) return;
                weaveDrawn = asked;
                if (S.weaveFocusQuery) {
                    S.weaveFocusQuery = null;
                    if (d.focus) { S.weaveFocus = { id: d.focus.id, label: d.focus.label }; }
                }
                // The node whose world was asked for is gone, and this is the whole graph.
                const gone = S.weaveFocus && !d.focus;
                if (gone) S.weaveFocus = null;
                weaveGraph.graphData({ nodes: d.nodes || [], links: d.links || [] });
                weaveLoaded = true;
                const n = (d.nodes || []).length;
                if (gone || n !== S.weaveCount) { S.weaveCount = n; render(); } // refresh the coach hint
            } catch (e) {}
        }
        // P2 contextual view: focus the Workspace on one node's local world
        // (2 hops). The chip above the graph names the focus; ✕ (or focusing
        // your own node) returns to the whole constellation.
        function weaveFocusOn(id, label) {
            S.weaveFocus = { id: id, label: label };
            S.nodePop = null;
            render(); loadWeaveGraph(true);
        }
        // Intent-route: "покажи X у моєму світі" → the show-in-world skill ran;
        // jump to the Workspace with the term pending — the feed resolves it.
        function enterWorkspaceFocused(query) {
            S.mode = 'ambient';
            if (S.ambientView !== 'workspace') {
                S.ambientView = 'workspace';
                try { localStorage.setItem('semitexa_os_ambient_view', 'workspace'); } catch (e) {}
            }
            S.weaveFocus = null;
            S.weaveFocusQuery = query;
            weaveLoaded = false;
            render(); // syncWorkspace() at the end of render inits + loads the graph
            loadWeaveGraph(true);
        }
        // attach-folder intent: folders live on the USER'S machine — only the
        // client-side bridge can see them. Resolve the name here (root listing,
        // exact match first, then contains), then complete via /os/weave/attach
        // with narrate=1 so the confirmation lands in the chat (proactive poll).
        async function completeAttachIntent(folder, connectTo) {
            const fail = (msg) => { S.cue = { title: boot.assistantName, body: msg }; render(); setTimeout(() => { S.cue = null; render(); }, 5200); };
            try {
                const r = await bridgeFetch('/list?path=', { signal: AbortSignal.timeout(2500) });
                if (!r.ok) throw 0;
                const d = await r.json();
                const dirs = (d.entries || []).filter(e => e.type === 'dir');
                const q = folder.toLowerCase();
                const hit = dirs.find(e => e.name.toLowerCase() === q)
                    || dirs.find(e => e.name.toLowerCase().startsWith(q))
                    || dirs.find(e => e.name.toLowerCase().includes(q));
                if (!hit) { fail(t('cant_find_folder_prefix', 'I couldn\u2019t find a "') + folder + t('folder_under', '" folder under ') + d.root + '.'); return; }
                const path = d.path.replace(/\/$/, '') + '/' + hit.name;
                await post('/os/weave/attach', { path: path, kind: 'folder', connect_to: connectTo || '', narrate: '1' });
                markWeaveStale();
            } catch (e) {
                fail(t('cant_reach_files', 'I can\u2019t reach your files \u2014 the desktop bridge isn\u2019t running.'));
            }
        }
        function weaveFocusClear() {
            S.weaveFocus = null;
            render(); loadWeaveGraph(true);
        }
        // The graph changed server-side (a skill or the background weaver wrote
        // to it). Visible Workspace → refetch NOW so the constellation grows in
        // front of the user; hidden → just invalidate the cache, syncWorkspace
        // refetches on the next entry.
        function markWeaveStale() {
            const visible = weaveGraph && !weaveLayer.hidden;
            if (visible) { loadWeaveGraph(true); } else { weaveLoaded = false; }
        }
        function syncWorkspace() {
            const show = (S.mode === 'ambient' && S.ambientView === 'workspace');
            weaveLayer.hidden = !show;
            // Route pointer events: while browsing the graph (no modal), #root is
            // click-through so the graph behind stays interactive; opening the
            // editor drops the class so the form captures normally.
            root.classList.toggle('os-root--graph', show && !S.nodeEditor && !S.nodePop);
            if (!show) {
                return;
            }
            if (!weaveGraph) {
                initWeaveGraph();
                // Dev affordance: ?debug exposes the graph instance — automated
                // tests need exact node coords (the force sim drifts under them).
                try { if (new URLSearchParams(location.search).has('debug')) window.__wg = weaveGraph; } catch (e) {}
            }
            weaveResize();
            loadWeaveGraph();
        }

        const seenWindows = new Set();
        let drawn = ''; // the mode on screen
        function render() {
            // Any full re-render (dialog/webapp fetch, history, proactive poll) rebuilds
            // innerHTML and would take the caret out of the field one is typing in, the
            // search or the chat: remember where it stands, so it can be put back below.
            // Not into another mode: a window that opens there wants no keyboard over it.
            const at = document.activeElement;
            const ofAccount = at?.closest('.os-accountswitch') ? at.dataset.act : '';
            const typing = S.mode === drawn && ['launcher-input', 'intent-input'].includes(at?.id) ? { id: at.id, from: at.selectionStart, to: at.selectionEnd } : null;
            // The mode kept for a reload has been read, or the reload was declined and one is elsewhere by now.
            if (S.mode !== drawn) history.replaceState(null, '');
            drawn = S.mode;
            let stage = '';
            if (S.mode === 'ambient') stage = ambientHTML();
            else if (S.mode === 'focus') stage = focusHTML();
            else if (S.mode === 'chill') stage = chillHTML();
            // A window that has just come is the one in front.
            (S.dialogs || []).forEach(d => { if (!seenWindows.has(d.id)) { seenWindows.add(d.id); S.focusedId = d.id; } });
            document.documentElement.classList.toggle('os-has-taskbar', hasTaskbar());
            const railClass = (S.xray ? ' with-rail' : '') + (S.mode === 'chill' ? ' chill' : '');
            root.innerHTML = '<div class="os-shell">' + topbarHTML()
                + '<div class="os-main"><div class="os-stage' + railClass + '">' + stage + '</div>'
                + (S.xray ? xrayHTML() : '') + '</div>' + taskbarHTML()
                + (ASSISTANT && windowsShown() && !(hasTaskbar() && S.chatDock === 'collapsed') ? chatDockHTML() : '') + cueHTML() + nodeEditorHTML() + nodePopHTML() + '</div>';
            // The graph's form is drawn once: what is typed in it stays, whatever is drawn anew around it.
            const form = document.getElementById('we-backdrop');
            if (form && S.nodeEditor.form) form.replaceWith(S.nodeEditor.form); else if (form) S.nodeEditor.form = form;
            if (S.nodeEditor?.form?.contains(at)) at.focus();
            if (ofAccount) root.querySelector('.os-accountswitch [data-act="' + ofAccount + '"]')?.focus();
            drawIcons();
            const li = document.getElementById('launcher-input');
            if (li && li.value) filterLauncher(S.launchQuery);
            // The caret goes to the end of a field that is asked for (S._focusLauncher on
            // entering Focus, S._focusInput in the chat), else back to where it stood.
            const caretTo = (id, asked) => {
                const field = root.querySelector('#' + id);
                const back = typing && typing.id === id ? typing : null;
                if (!field || !(asked || back)) return false;
                field.focus();
                const end = field.value.length;
                field.setSelectionRange(asked ? end : back.from, asked ? end : back.to);
                return true;
            };
            if (caretTo('launcher-input', S._focusLauncher)) S._focusLauncher = false;
            if (caretTo('intent-input', S._focusInput)) S._focusInput = false;
            const pt = document.getElementById('pop-title') || document.getElementById('we-add-title');
            if (pt && S._popFocus) { pt.focus(); S._popFocus = false; }
            const scroll = document.getElementById('os-scroll');
            if (scroll) scroll.scrollTop = scroll.scrollHeight; // keep the newest turn in view
            const dockScroll = document.getElementById('os-dock-scroll');
            if (dockScroll) dockScroll.scrollTop = dockScroll.scrollHeight; // same, inside the chat dock
            syncDialogs();
            syncWorkspace();
        }

        // ---------- backend wiring (Ambient) ----------
        // The console's routes are authenticated, so every write carries the
        // double-submit CSRF token the server put in a readable cookie. Without
        // it CsrfListener answers 403 and the shell looks broken for no visible
        // reason.
        // The CSRF rule lives in Platform UI's client core (loaded before this
        // script); the shell does not keep its own copy of it.
        function csrfToken() {
            const core = window.SemitexaUi && window.SemitexaUi.core;
            return core && typeof core.readCsrfToken === 'function' ? core.readCsrfToken() : '';
        }
        // A session can lapse while the shell is open. 401 means the answer is
        // the sign-in page, and only a navigation can render it.
        function signInAgain() {
            loadAgain();
        }
        // The desktop loads itself again, and its windows with it. One that shows a new token has the
        // browser ask first (settings-app.js). Somebody who stays to copy it is not asked again by the
        // next poll, but a minute later: a session that has ended still brings the sign-in page, and a
        // language picked meanwhile is still the desktop's.
        let asked = 0;
        function loadAgain() {
            if (asked) return;
            asked = setTimeout(() => { asked = 0; refreshPrefs(); }, 60000);
            window.location.reload();
        }
        // What was written in the chat and got no answer is there again when this tab loads the desktop anew,
        // for the same account alone: after a session that ended, somebody else may sign in here.
        const UNSENT = 'semitexa_os_unsent';
        let wentWith = null; // the copy this desktop left when it went
        function keepUnsent() {
            wentWith = null;
            if (S.queue.length === 0 && S.input.trim() === '') return;
            const copy = JSON.stringify({ account: boot.account, typed: S.input, waiting: S.queue, run: S.run });
            try { sessionStorage.setItem(UNSENT, copy); wentWith = copy; } catch (e) {}
        }
        function dropUnsent() {
            try { sessionStorage.removeItem(UNSENT); } catch (e) {}
        }
        // The browser may have kept the desktop alive behind another page, with all it had. Its copy is still there: it
        // goes, or a later load would send the same words again. It is not: a desktop loaded meanwhile has taken it,
        // and may have been given the yes it waits for. Then this one has nothing of its own, and starts anew.
        function cameBack() {
            let there = null;
            try { there = sessionStorage.getItem(UNSENT); } catch (e) {}
            if (there === wentWith) { dropUnsent(); return; }
            // The load may be declined, for text one of the windows has not saved: the chat is an empty one even then.
            S.queue = []; S.run = S._chillPending = null; S.input = '';
            render();
            loadAgain();
        }
        // Whoever it belongs to may have signed out meanwhile, and what is pressed on it goes as the one who is signed in
        // now. So it goes away shut, and is opened when the server has said that this is the same account.
        function shut(on) {
            document.body.inert = on;
            document.body.style.visibility = on ? 'hidden' : '';
            if (on) document.activeElement?.blur(); // a window that has the keyboard keeps it, inert or not
        }
        let whoseAsked = 0; // the answer to an earlier question says nothing once there is a later one
        async function whoseIsIt() {
            const question = ++whoseAsked;
            shut(true);
            let account = null;
            try { account = (await (await read('/os/preferences', { signal: AbortSignal.timeout(8000) })).json()).account; } catch (e) {}
            if (question !== whoseAsked) return;
            if (account === boot.account) {
                shut(false);
                refreshPrefs(); // a language picked before it went may still wait for its load
                processQueue();
                return;
            }
            loadAgain();
            // Still here: the load takes its time, and another one would only break it off, or somebody stays for text
            // that one of the windows has not saved.
            setTimeout(() => { if (question === whoseAsked) whoseIsIt(); }, 5000);
        }
        function takeUnsent() {
            let left = null;
            try { left = JSON.parse(sessionStorage.getItem(UNSENT)); } catch (e) {}
            dropUnsent();
            if (!ASSISTANT || !left || left.account !== boot.account) return;
            S.input = left.typed; S.queue = left.waiting;
            if (S.queue.length === 0) return;
            S.run = left.run || { intent: S.queue[0].text, ref: S.queue[0].ref, stage: 'plan' };
            // What was on its way then has nobody to bring its answer to.
            const asks = { plan: 'unanswered', execute: 'confirm' }[S.run.stage];
            if (asks) { S.run.stage = asks; S.run.why = t('loaded_again', 'The page was loaded again.'); }
            askHere();
        }
        // Never from what the browser has kept: after Back it answers with what the one before was told.
        // Both name the account this desktop was drawn for: the tabs of a browser share the session, and somebody else may
        // have signed in with another one. Then the answer is 401 (Pipeline\OsDesktopOfAnother), and it loads itself again.
        const HEADERS = { 'Accept': 'application/json', ...(boot.account ? { 'X-OS-Account': boot.account } : {}) };
        function read(url, more = {}) {
            return fetch(url, { headers: HEADERS, cache: 'no-store', ...more });
        }
        // Where nothing of the OS's own comes back (an error, a gateway's page, no network), `unanswered` says why.
        async function post(url, body) {
            const unanswered = (why) => ({ decision: 'error', unanswered: why });
            try {
                const token = csrfToken();
                const headers = { 'Content-Type':'application/json', ...HEADERS };
                if (token) headers['X-CSRF-Token'] = token;
                const res = await fetch(url, { method:'POST', headers, body: JSON.stringify(body) });
                if (res.status === 401) { signInAgain(); return unanswered(t('signed_out', 'The session had ended.')); }
                const failed = unanswered(t('bad_response', 'The site answered with an error: ') + res.status + '.');
                const txt = await res.text();
                try { const said = JSON.parse(txt); return res.ok ? said : { ...said, ...failed }; } catch (e) { return failed; }
            } catch (e) { return unanswered(t('network_error', 'The site cannot be reached.')); }
        }
        function pushSurface(sf) { sf.id = 's' + (sid++); S.surfaces = [sf, ...S.surfaces].slice(0, 4); }
        // Real per-skill execution units (replaces the metaphor units).
        function unitsFor(skills, status, exit) {
            return (skills || []).filter(Boolean).map(name => ({ name, status, busy: status === 'running', exit }));
        }
        function unitsFromOutcome(resp) {
            const skills = (Array.isArray(resp.pipeline) && resp.pipeline.length) ? resp.pipeline.map(s => s.skill) : (resp.skill ? [resp.skill] : []);
            if (resp.decision !== 'executed') return unitsFor(skills, 'idle', resp.exit_code);
            const ok = resp.exit_code === 0 || resp.exit_code == null;
            return unitsFor(skills, ok ? 'done' : 'failed', resp.exit_code);
        }

        function observe(resp) {
            // Render by the surface the backend arbiter declared (minimal-sufficient).
            const surf = resp.surface || 'window';
            const title = resp.skill || boot.assistantName;
            const body = ((resp.output && resp.output.trim()) ? resp.output : (resp.message || '')) || '';
            const meta = (typeof resp.exit_code === 'number') ? 'exit ' + resp.exit_code : '';
            if (surf === 'none') return;
            if (surf === 'cue') { S.cue = { title, body: body || t('done_cue', 'Done.') }; setTimeout(() => { S.cue = null; render(); }, 4200); return; }
            if (surf === 'inline') { pushSurface({ kind: 'inline', title, taxo: t('taxo_inline', 'inline card'), body, meta }); return; }
            if (surf === 'readout') { pushSurface({ kind: 'inline', title, taxo: t('taxo_readout', 'readout'), body, meta }); return; }
            pushSurface({ kind: 'window', title, taxo: t('taxo_window', 'full window'), body, meta });
        }

        function submit() {
            const inp = document.getElementById('intent-input');
            const val = ((inp && inp.value) || '').trim();
            if (!val) return;
            if (inp) inp.value = '';
            S.input = '';
            // Everything goes through the model — including introducing yourself.
            // The planner extracts your name from any phrasing (set-user-name),
            // so onboarding is a real conversation, not client-side parsing.
            // Stay in the current zone — Ambient shows the full conversation; Focus
            // and Chill surface it in the chat dock. Make sure that dock is open so
            // the reply is visible.
            if (S.mode !== 'ambient' && S.chatDock === 'collapsed') setChatDock('open');
            S.queue.push(message(val));
            S._focusInput = true;
            render();
            processQueue();
        }
        // A message has a mark of its own, and so has each yes. The site writes it into the conversation, beside the
        // words and beside what came of them, so an answer is told from any other when the request itself brought none.
        const mark = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
        const message = (text) => ({ text, ref: mark() });
        const UNREAD = 600; // ms in which nobody has read a question that has just come
        /**
         * What waits for the person is on the screen: the Workspace has no place for it, nor has a chat folded away beside
         * the windows. And a question takes no yes in its first moment: that press was meant for what stood there before.
         */
        function askHere() {
            if (S.mode === 'ambient') S.ambientView = 'chat'; // for now: the view they have picked is kept as it is
            else if (S.chatDock === 'collapsed') setChatDock('open');
            if (S.run.stage !== 'confirm') return;
            S.run.shown = Date.now();
            setTimeout(render, UNREAD);
        }
        // Nothing came back. The words stay, with a card that says why, and it is the person who sends them again:
        // the site may have had them, and be at the answer still. The poll looks for it (pollProactive).
        async function noAnswer(stage, why) {
            S.run.stage = stage; S.run.why = why;
            askHere(); log('no answer', 'danger'); render();
            await refreshHistory();
        }
        /** What the conversation has under the mark of what got no answer: of the message, or of any yes to the question on the card. */
        const heard = (role) => S.history.findLast(turn => turn.role === role && (S.run.yes?.length ? S.run.yes : [S.run.ref]).includes(turn.meta.ref));
        // Two skills leave their second half to the shell, whatever the message ended with: the window of another skill, a
        // question, the assistant's own words. One that failed (or was refused) is not among those that are done.
        const HALF_HERE = {
            'show-in-world': (given) => { if (given.query) enterWorkspaceFocused(String(given.query)); },
            'attach-folder': (given) => { if (given.folder) completeAttachIntent(String(given.folder), String(given.connect_to || '')); },
        };
        // It may take the chat off the screen, and a question with it: that waits until nothing is asked any more.
        const keepForLater = (done) => { S.run.later = [...(S.run.later || []), ...(done || [])]; };
        const finish = (done) => (done || []).forEach(one => HALF_HERE[one.skill]?.(one.arguments));
        /** The answer is in the conversation after all, with all that came with it: what it asks, and what is left to the shell. */
        function answeredMeanwhile() {
            const came = S.run?.why ? heard('assistant') : undefined;
            if (!came) return;
            const { decision, skill, question, ref, yes, done } = came.meta;
            if (decision === 'needs_confirmation' && !question) return; // it does not say what it asks a yes for
            keepForLater(done);
            if (question) {
                // It was another question. Where that one has had its yes, in another tab, what came of it is further on.
                S.run = { ...S.run, stage: 'confirm', decision, message: came.text, reason: '', skill: question.skill, arguments: question.arguments, pipeline: question.pipeline || [], policy: question.risk_level, ref, yes: yes ? [yes] : [], taken: !!yes, why: yes ? t('answered_before', 'A yes to this has come before. What came of it shows here.') : '' };
                askHere(); render();
                if (yes && yes !== ref) answeredMeanwhile();
                return;
            }
            if (decision === 'dialog_exists') {
                S.run = { ...S.run, stage: 'dialog_exists', decision, message: came.text, skill, why: '' };
                askHere(); fetchDialogs(); render();
                return;
            }
            finish(S.run.later);
            S.run = null; S.queue.shift(); render();
            refreshSuggestions(); refreshPrefs(); markWeaveStale(); // as after any answer
            showNewWindows().then(() => { S._chillPending = null; render(); processQueue(); });
        }
        // Process queued messages one at a time. Non-blocking: the input stays
        // live so more can be sent while this runs; each is answered in turn.
        // Pauses while an interactive gate (S.run) is open.
        async function processQueue() {
            if (S.busy || S.run || S.queue.length === 0 || document.body.inert) return;
            const { text, ref } = S.queue[0]; // peek — the message stays shown until answered
            if (S.mode !== 'chill') S.mode = 'ambient'; // stay in the zone the intent came from
            const run = S.run = { intent: text, ref, stage: 'plan', decision: 'plan' }; S.units = []; S.busy = true; startBusyHints();
            log('intent · "' + text + '"', 'accent'); render();
            const resp = await post('/os/intent', { intent: text, ref });
            S.busy = false; stopBusyHints();
            if (S.run !== run) { processQueue(); return; } // it was let go of meanwhile (cameBack)
            S.units = unitsFromOutcome(resp);
            if (resp.unanswered) { await noAnswer('unanswered', resp.unanswered); return; }
            await settle(resp);
        }
        // What came of a message, or of a yes: an answer, or the next thing to ask about.
        async function settle(resp) {
            const d = resp.decision;
            S.run.decision = d; S.run.message = resp.message; S.run.reason = resp.reason; S.run.skill = resp.skill; S.run.policy = resp.risk_level; S.run.arguments = resp.arguments; S.run.pipeline = resp.pipeline || [];
            refreshSuggestions(); // the system just learned something — re-adapt the chips
            refreshPrefs();       // a rename intent may have changed the assistant's name
            markWeaveStale();     // a skill (remember/…) may have grown the graph
            keepForLater(resp.done);

            if (d === 'needs_confirmation') { S.run.stage = 'confirm'; askHere(); log('planner · propose_skill · ' + (resp.skill||'')); render(); return; }
            if (d === 'dialog_exists') { S.run.stage = 'dialog_exists'; askHere(); log('already open · ' + (resp.skill||''), 'accent'); fetchDialogs(); render(); return; }

            // Everything else is terminal — the exchange is in the DB now.
            finish(S.run.later);
            S.queue.shift();
            if (d === 'open_dialog') {
                log('open dialog · ' + (resp.skill||''), 'accent');
                // A Chill chip's first pick sticks: later presses open directly.
                if (S._chillPending && resp.skill) { saveChillApp(S._chillPending, resp.skill); }
                S._chillPending = null;
                S.run = null; S.surfaces = [];
                await refreshHistory();
                // Chill-launched leisure apps (game/music/video) open right in Chill;
                // otherwise the tool surfaces in Focus.
                const zone = (S.mode === 'chill') ? 'chill' : 'focus';
                setTimeout(function () { S.mode = zone; fetchDialogs().then(render); }, 1400);
                processQueue();
                return;
            }
            if (d === 'answer') log('planner · answer');
            else if (d === 'ask') log('planner · ask (clarify)');
            else if (d === 'refuse') log('planner · refuse (safety stop)', 'danger');
            else if (d === 'executed') log('executed · ' + (resp.skill||''));
            else log('error', 'danger');
            S.run = null; S.surfaces = [];
            await refreshHistory();
            if (d === 'executed' || (resp.done || []).length) await showNewWindows();
            S._chillPending = null; // any terminal outcome ends the pending chip pick
            processQueue(); // next queued message, if any
        }
        // A skill may have opened a window as a side effect (e.g. open-web-app
        // wraps a site as a dialog). If a new dialog appeared, reveal it: once
        // nothing is asked any more, since Focus takes the question off the screen.
        async function showNewWindows() {
            const beforeIds = dialogsKnown ? (S.dialogs || []).map(x => x.id) : null; // null: what was open before is not known yet
            await fetchDialogs();
            fetchWebApps(); // an open-web-app may have registered a new app
            const fresh = beforeIds ? (S.dialogs || []).filter(x => beforeIds.indexOf(x.id) === -1) : [];
            if (!fresh.length) return;
            // A leisure intent that opened a window as a side effect (e.g.
            // YouTube via open-web-app) also settles the chip's choice.
            if (S._chillPending) { saveChillApp(S._chillPending, fresh[0].skill); }
            if (S.mode !== 'chill') S.mode = 'focus';
            render();
        }
        async function approve() {
            const r = S.run; if (!r) return;
            const isPipe = Array.isArray(r.pipeline) && r.pipeline.length > 1;
            const yes = mark();
            r.stage = 'execute'; r.why = ''; r.yes = [...(r.yes || []), yes]; S.busy = true; startBusyHints();
            S.units = unitsFor(isPipe ? r.pipeline.map(s => s.skill) : (r.skill ? [r.skill] : []), 'running');
            log('execute · SkillExecutor · headless invoke'); render();
            const resp = isPipe
                ? await post('/os/pipeline', { intent: r.intent, ref: yes, question: r.ref, steps: r.pipeline })
                : await post('/os/skill', { intent: r.intent, ref: yes, question: r.ref, skill: r.skill, arguments: r.arguments || {} });
            S.busy = false; stopBusyHints();
            if (S.run !== r) { processQueue(); return; } // the same
            S.units = unitsFromOutcome(resp);
            if (resp.yes !== undefined) { // it has had one: that one is done, and not this
                r.taken = true; r.yes = resp.yes ? [resp.yes] : r.yes;
                await noAnswer('confirm', resp.error);
                return;
            }
            if (resp.unanswered) { await noAnswer('confirm', resp.unanswered); return; }
            r.ref = yes; r.yes = []; // what it asks next, it asks under this
            log('observe · ' + (resp.skill||r.skill));
            await settle(resp);
        }

        // ---------- dialogs (Focus / Chill zone) — persistent #wm-layer window manager ----------
        const wmLayer = document.getElementById('wm-layer');
        const winZ = {};
        let zTop = 100;

        // ---------- native bridge (OS mode) ----------
        // On the native desktop, windows open as top-level chromium --app
        // windows framed by semitexa-wm. The bridge is a tiny local daemon on
        // the machine itself; the shell just asks it to open a URL (BRIDGE is
        // resolved at boot from boot.bridgeUrl).
        //
        // The env flag only PERMITS os mode; this probe confirms the bridge is
        // actually up before we promote a single dialog. Success flips the live
        // source of truth S.windowMode to 'os'; failure leaves us on iframes.
        async function probeBridge() {
            if (!OS_PERMITTED) return;
            // Down → stay in web (iframe) mode. The desktop waits three seconds at most; a bridge that
            // was only busy (it opens one window at a time) still turns os mode on when it answers.
            const answered = fetch(BRIDGE + '/', { mode: 'no-cors' }).then(() => { S.windowMode = 'os'; }, () => {});
            await Promise.race([answered, new Promise(done => setTimeout(done, 3000))]);
        }
        const OPEN_WAIT = 10000; // a bridge that took the request and says nothing: the window opens in the page
        async function nativeOpen(url) {
            try {
                const r = await bridgeFetch('/open?url=' + encodeURIComponent(url) + '&w=1100&h=700', { signal: AbortSignal.timeout(OPEN_WAIT) });
                return r.ok;
            } catch (e) { return false; }
        }
        // Ask the bridge to spawn a real native program (not a web view) — e.g.
        // a genuine Alpine shell for the Terminal. The capability web mode can't
        // offer: no sandbox, a real tty on the real machine.
        async function nativeOpenApp(app) {
            try {
                const r = await bridgeFetch('/open?app=' + encodeURIComponent(app), { signal: AbortSignal.timeout(OPEN_WAIT) });
                return r.ok;
            } catch (e) { return false; }
        }
        const nativeDiverted = new Set();
        // In OS mode a dialog is a REAL native window, not an in-page iframe.
        // A web-app resolves to its external URL; every other dialog opens its
        // own entry route (origin + d.entry — e.g. /os/app/calendar) as a
        // chromium --app window framed by semitexa-wm. Either way the
        // server-side dialog is closed so it never also renders in-page.
        async function divertDialog(d) {
            if (nativeDiverted.has(d.id)) return;
            nativeDiverted.add(d.id);
            let opened = false;
            if (d.skill === 'Terminal') {
                // A real program, not a web surface: the bridge spawns an actual
                // Alpine shell (xterm) rather than a chromium window of the web
                // console route. Web mode keeps the sandboxed console surface.
                opened = await nativeOpenApp('terminal');
            } else {
                let url = null;
                if ((d.skill || '').indexOf('webapp:') === 0) {
                    if (!(S.webApps || []).length) await fetchWebApps();
                    const app = (S.webApps || []).find(a => 'webapp:' + a.id === d.skill);
                    url = app ? app.url : null;
                } else if (d.entry) {
                    url = location.origin + d.entry;
                }
                if (url) opened = await nativeOpen(url);
            }
            if (!opened) {
                // No native window came: the dialog is shown in the page, where it would have been without a bridge.
                inPage.add(d.id);
                if (!S.dialogs.some(x => x.id === d.id)) S.dialogs = [...S.dialogs, d];
                render();
                return;
            }
            try { await post('/os/dialog/close', { id: d.id }); } catch (e) {}
        }

        // Which answer about the windows is the newest: an older list that arrives late would take
        // away a window opened since, with what was typed in it.
        let dialogsAsked = 0, dialogsKnown = 0;
        // Windows that stand in the page because the bridge had not answered yet: they stay there when
        // it does, with what is typed in them. Only a window opened after that is a native one.
        const inPage = new Set();
        async function fetchDialogs() {
            await bridgeProbed; // the launcher is there before the bridge answered; where windows open is settled first
            const asked = ++dialogsAsked;
            try {
                const r = await read('/os/dialogs');
                const j = await r.json();
                if (asked < dialogsKnown) return;
                dialogsKnown = asked;
                S.dialogs = j.dialogs || [];
                // Whether any window was open, kept before OS mode diverts them out of S.dialogs
                // (an emptied in-page set there does not mean nothing is open) and never lowered:
                // a later answer that reads the list after a diversion closed its records must not
                // let openHomeApp open over a native window (review, os#65).
                S.dialogsOpen = Math.max(S.dialogsOpen || 0, S.dialogs.length);
                if (isOsMode()) {
                    // In OS mode every dialog is a real native window (bridge),
                    // never an in-page iframe: divert them all and clear the
                    // in-page window set so syncDialogs() renders nothing here.
                    const divert = S.dialogs.filter(d => !inPage.has(d.id));
                    S.dialogs = S.dialogs.filter(d => inPage.has(d.id));
                    divert.forEach(divertDialog);
                } else S.dialogs.forEach(d => inPage.add(d.id));
            } catch (e) {}
        }
        // The user's registered external apps (for the "Your apps" launcher).
        async function fetchWebApps() {
            if (!HAS_WEB_APPS) return;
            try {
                const r = await read('/os/webapps');
                const j = await r.json();
                S.webApps = j.apps || [];
            } catch (e) {}
        }
        async function openWebApp(id) {
            if (!HAS_WEB_APPS) return;
            await bridgeProbed;
            if (isOsMode()) {
                if (!(S.webApps || []).length) await fetchWebApps();
                const app = (S.webApps || []).find(a => a.id === id);
                // Refused by the bridge, it opens as a dialog below, like every other app.
                if (app && await nativeOpen(app.url)) return;
            }
            const before = (S.dialogs || []).length;
            const r = await post('/os/webapp/open', { id });
            // Asked of the bridge once already: a second request may wait there and open a second window.
            if (isOsMode() && r && r.dialog) inPage.add(r.dialog.id);
            await fetchDialogs();
            if ((S.dialogs || []).length >= before) { if (S.mode !== 'chill') S.mode = 'focus'; render(); }
        }
        async function removeWebApp(id) {
            if (!HAS_WEB_APPS) return;
            await post('/os/webapp/remove', { id });
            await fetchWebApps();
            render();
        }
        // Type-to-filter IN PLACE (no re-render → the input keeps focus + cursor).
        // An empty query shows the browse gradation; any query swaps to the flat
        // results grid, filtered by each tile's name and what it says it is for,
        // and toggles the "no match" row + the clear button.
        function filterLauncher(q) {
            S.launchQuery = q;
            const query = (q || '').trim().toLowerCase();
            const clr = document.querySelector('.os-launcher__clear');
            if (clr) clr.style.display = query ? '' : 'none';
            const def = document.querySelector('.os-launcher-default');
            const res = document.querySelector('.os-launcher-results');
            if (def) def.hidden = !!query;
            if (res) res.hidden = !query;
            if (!query || !res) return;
            const grid = res.querySelector('.os-launcher-grid');
            if (!grid) return;
            // By name first, then by what the app is for; the first is what Enter opens.
            const starts = (text) => (' ' + text).indexOf(' ' + query) !== -1;
            const rank = (el) => starts(el.dataset.name) ? 0 : el.dataset.name.indexOf(query) !== -1 ? 1 : starts(el.dataset.about) ? 2 : -1;
            const tiles = Array.from(grid.children).map(el => ({ el, at: rank(el) }));
            const found = tiles.filter(x => x.at !== -1).sort((a, b) => a.at - b.at);
            tiles.forEach(x => { x.el.hidden = x.at === -1; x.el.classList.remove('first'); });
            found.forEach(x => grid.appendChild(x.el));
            if (found.length) found[0].el.classList.add('first');
            const visible = found.length;
            const empty = res.querySelector('.os-launcher-empty');
            if (empty) {
                empty.hidden = visible !== 0;
                const qs = empty.querySelector('.q'); if (qs) qs.textContent = q;
            }
        }
        // Enter in the search box opens the first visible app — reuses that tile's
        // own button handler, so UI-skills and web apps both just work.
        function openFirstLauncherMatch() {
            const grid = document.querySelector('.os-launcher-grid'); if (!grid) return;
            const el = Array.from(grid.querySelectorAll('.os-launch-tile')).find(x => !x.hidden);
            const btn = el && el.querySelector('button[data-act="open-dialog"], button[data-act="open-webapp"]');
            if (btn) { btn.click(); return; }
            askFromLauncher();
        }
        // Nothing by that name: the same words go to the assistant, in the chat beside the desktop.
        function askFromLauncher() {
            const li = document.getElementById('launcher-input');
            const said = ((li && li.value) || '').trim();
            if (!ASSISTANT || !said) return;
            S.launchQuery = ''; S._focusInput = true;
            if (S.chatDock === 'collapsed') setChatDock('open');
            S.queue.push(message(said)); render(); processQueue();
        }
        // Pull the adaptive Ambient chips. We send the client's *local* wall-clock
        // context (hour + weekend) so suggestions match the user's real time of
        // day regardless of the server timezone. Called on entry and after each
        // intent, so the chips adapt as the system listens.
        async function refreshSuggestions() {
            if (!ASSISTANT) return;
            try {
                const now = new Date();
                const weekend = (now.getDay() === 0 || now.getDay() === 6) ? 1 : 0;
                const r = await read('/os/suggestions?hour=' + now.getHours() + '&weekend=' + weekend + '&limit=4');
                const d = await r.json();
                S.suggestions = Array.isArray(d.suggestions) ? d.suggestions : [];
                render();
            } catch (e) {}
        }
        // Re-read the assistant's name (it can change via a rename intent or the
        // Settings dialog) and re-render so it takes effect everywhere at once.
        async function refreshPrefs() {
            try {
                const r = await read('/os/preferences');
                const d = await r.json();
                let changed = false;
                if (d && d.assistant_name) { boot.assistantName = d.assistant_name; changed = true; }
                // A chat command ("switch to light mode") changes the mode server-side;
                // reflect it here so the toggle + look update within a poll.
                if (d && d.theme_mode && d.theme_mode !== S.themeMode) {
                    S.themeMode = d.theme_mode;
                    try { localStorage.setItem('semitexa_os_theme_mode', d.theme_mode); } catch (e) {}
                    applyThemeMode();
                    changed = true;
                }
                // A chat command ("перейди на українську") changed the OS
                // language server-side: the string bundle rides on the BOOT
                // payload, so a full reload is the one honest way to re-render
                // every surface in the new language.
                // Not over a chat message that waits: whatever takes the last one away asks for these again.
                if (d && typeof d.locale === 'string' && d.locale !== '' && d.locale.toLowerCase().split(/[-_]/)[0] !== boot.locale && S.queue.length === 0) { // boot names the bare language
                    history.replaceState({ mode: S.mode, spoke: boot.locale }, ''); // where the window is in which it was picked
                    loadAgain();
                }
                // Chill chips: a chat skill may have changed/reset a remembered
                // leisure app — the map is server-owned, mirror it verbatim.
                if (d && d.chill_apps && typeof d.chill_apps === 'object') S.chillApps = d.chill_apps;
                // A chat skill added/removed a layout or changed the hotkey;
                // swap the whole state in and re-arm the switcher/remapper.
                if (d && d.input_layouts) {
                    const next = normalizeInputLayouts(d.input_layouts);
                    if (JSON.stringify(next) !== JSON.stringify(S.inputLayouts)) { S.inputLayouts = next; changed = true; }
                }
                // Reconcile the wall-clock timezone once per session: the browser
                // knows where the user actually is; time-aware skills and the
                // planner's date anchor parse against this preference. An owner who acts
                // as the user is somewhere else: the user's zone stays.
                if (d && !S.tzSynced) {
                    S.tzSynced = true;
                    try {
                        const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
                        if (tz && tz !== d.timezone && !actsAs()) post('/os/preferences', { timezone: tz });
                    } catch (e) {}
                }
                if (changed) render();
            } catch (e) {}
        }
        // The persisted dialog transcript, rendered as a chat thread.
        function conversationHTML() {
            // Persisted turns + any queued (sent-but-not-yet-answered) user
            // messages, so a message shows the instant it is sent.
            // One the site has already stands there by itself.
            const turns = (S.history || []).concat(
                (S.queue || []).filter(({ ref }) => !S.history.some(turn => turn.meta.ref === ref)).map(({ text }) => ({ role: 'user', text, meta: {} }))
            );
            const calendarSkills = ['calendar-create', 'calendar-lookup', 'Calendar'];
            const rows = turns.map(function (turn) {
                const who = turn.role === 'user' ? 'user' : 'assistant';
                const tag = (who === 'assistant' && turn.meta && turn.meta.skill)
                    ? '<span class="os-msg__tag">' + esc(turn.meta.skill) + '</span>' : '';
                // A clickable affordance to open the calendar dialog in Focus,
                // shown under calendar-related answers.
                const cta = (who === 'assistant' && turn.meta && calendarSkills.indexOf(turn.meta.skill) !== -1)
                    ? '<button type="button" class="os-msg__cta" data-act="open-calendar">' + ico('calendar', 15) + ' ' + t('open_calendar', 'Open calendar') + '</button>'
                    : '';
                return '<div class="os-msg os-msg--' + who + '"><div class="os-msg__bubble">' + esc(turn.text) + tag + '</div>' + cta + '</div>';
            }).join('');
            // The "typing" indicator is a row INSIDE the chat container, so it
            // aligns with the message bubbles instead of sliding to the far left.
            const typing = S.busy
                ? '<div class="os-msg os-msg--assistant"><div class="os-msg__bubble os-typing"><span></span><span></span><span></span></div></div>'
                : '';
            return '<div class="os-chat">' + rows + typing + '</div>';
        }
        // Load the saved transcript from the DB so returning to Ambient shows the
        // whole conversation, not a blank screen.
        let historyMissed = false; // an error, or no network: what is on screen stays, and the poll asks again
        async function refreshHistory() {
            if (!ASSISTANT) return;
            let turns = null;
            try {
                const r = await read('/os/conversation');
                turns = (await r.json()).turns;
            } catch (e) {}
            historyMissed = !Array.isArray(turns);
            const same = historyMissed || JSON.stringify(turns) === JSON.stringify(S.history);
            if (!historyMissed) S.history = turns;
            // The poll asks every few seconds while a card says that no answer came, and its buttons are being used.
            if (!same || !S.run?.why) render();
            answeredMeanwhile();
        }
        // The OS process registry powers the Chill "Processes" panel — every
        // producer (PHP packages, iframe apps, the native bridge) reports into
        // it, so one fetch shows internal AND external work.
        async function refreshProcesses() {
            try {
                const r = await read('/os/process/list');
                if (!r.ok) { S.processes = []; return; }
                const d = await r.json();
                S.processes = Array.isArray(d.processes) ? d.processes : [];
            } catch (e) { S.processes = []; }
        }
        // Phase 2: push, not poll. The process feed (os.process.feed) re-runs on
        // every os_process write and rides the page's KISS stream, subscribed
        // through HUG by ui-core's openFeedChannel. The 3.5s poll below stays
        // armed but only fires while the feed is NOT live — first paint before
        // the first frame, no ui-core on the page, or no KISS session.
        function watchProcesses() { startProcessFeed(); refreshProcesses().then(render); }
        let procChannel = null, procFeedLive = false;
        function startProcessFeed() {
            if (procChannel) return;
            const core = window.SemitexaUi && window.SemitexaUi.core;
            if (!core || !core.openFeedChannel) return;
            procChannel = core.openFeedChannel({
                feed: 'os.process.feed',
                dataEvent: 'ui.collection.data',
                errorEvent: 'ui.collection.error',
                onData: (envelope) => {
                    procFeedLive = true;
                    S.processes = (envelope && Array.isArray(envelope.data)) ? envelope.data : [];
                    if (S.mode === 'chill') render();
                },
                onError: () => {},
                // Paused, the channel stays: it goes live again by itself, and a second one would only add to it.
                onPull: (paused) => { procFeedLive = false; if (!paused) procChannel = null; },
            });
        }
        // Live skinning: the LLM skin generator writes a small `:root{}` override
        // (5 themable shell vars) to the server; the shell injects it so the WHOLE
        // interface reskins. Empty → the default navy/cyan look.
        async function applySkin() {
            try {
                const r = await read('/os/skin');
                if (r.status === 401) { signInAgain(); return; }
                const d = r.ok ? await r.json() : { css: '' };
                let el = document.getElementById('os-skin');
                const css = (d && d.css) || '';
                if (!css) { if (el) el.remove(); return; }
                if (!el) { el = document.createElement('style'); el.id = 'os-skin'; document.head.appendChild(el); }
                if (el.textContent !== css) el.textContent = css;
            } catch (e) {}
        }
        // Proactive channel: the assistant speaking first. Poll /os/proactive; a
        // new item (e.g. a task auto-completed) → refresh the thread so it appears
        // in the conversation, raise a cue toast, and badge the dock if collapsed.
        async function pollProactive() {
            if (!ASSISTANT) return;
            if (S.nodeEditor || S.nodePop) return; // don't re-render (and wipe form input) mid-edit
            if (historyMissed || S.run?.why) refreshHistory();
            try {
                const r = await read('/os/proactive?since=' + encodeURIComponent(PROACTIVE_CURSOR));
                if (r.status === 401) { signInAgain(); return; }
                const d = await r.json();
                if (d.cursor) setProactiveCursor(d.cursor);
                const items = d.items || [];
                if (!items.length) return;
                await refreshHistory();                 // pull the new turn(s) into the thread
                // The weaver spoke — the graph it narrates already changed; show it.
                if (items.some(i => i.meta && i.meta.kind === 'woven')) markWeaveStale();
                // ONE signal per context — never both (no bell, no double-notify):
                //  • Ambient    → the conversation IS on screen; a brief toast pings it.
                //  • other tab, chat folded → a badge on the chat-open icon (the FAB).
                //  • other tab, chat open   → the turn just appears in the dock; nothing extra.
                if (S.mode === 'ambient') {
                    const last = items[items.length - 1];
                    S.cue = { title: boot.assistantName, body: last.text };
                    setTimeout(() => { S.cue = null; render(); }, 5200);
                } else if (S.chatDock === 'collapsed') {
                    S.proactiveUnseen += items.length;
                }
                blip(760);
                render();
            } catch (e) {}
        }
        async function openDialog(skill) { await post('/os/dialog/open', { skill }); await fetchDialogs(); render(); }
        // The site's home app (tk-osbase-product-branding): on arrival with nothing open, the
        // product lands its people in the product. The server sends it only when this person's
        // own list holds it; the check here keeps a stale boot from opening anything else.
        async function openHomeApp() {
            const home = typeof boot.homeApp === 'string' ? boot.homeApp : '';
            if (!home || S.dialogsOpen !== 0 || !(boot.skills || []).some(s => s.is_ui && s.name === home)) return;
            if (S.mode !== 'chill') S.mode = 'focus';
            await openDialog(home);
        }
        // Once per arrival: after the bridge probe, so OS mode diverts windows from the first
        // paint, the open windows, then the home app when none is open.
        let arrived = false;
        function arrive() {
            if (arrived) return;
            arrived = true;
            bridgeProbed.then(fetchDialogs).then(openHomeApp).then(render);
        }
        // Open a REMEMBERED Chill app without the planner. Web apps go through
        // their own opener (webapp/open, or a native window in OS mode); UI
        // skills through dialog/open. If the app has vanished (uninstalled,
        // removed from the registry), forget the stale choice and fall back to
        // the normal intent flow so the assistant proposes options again.
        async function openChillApp(activity, skill, intentText) {
            blip(700);
            if (skill.indexOf('webapp:') === 0) {
                await openWebApp(skill.slice('webapp:'.length));
                if (isOsMode()) return; // native window raised — no dialog to check
                const ok = (S.dialogs || []).some(d => d.skill === skill);
                if (ok) { render(); return; }
            } else {
                await post('/os/dialog/open', { skill });
                await fetchDialogs();
                const opened = (S.dialogs || []).find(d => d.skill === skill);
                if (opened) { render(); focusDialog(opened.id); return; }
            }
            saveChillApp(activity, ''); // stale — forget it
            S._chillPending = activity;
            S.queue.push(message(intentText)); render(); processQueue();
        }
        // Persist a chip's app choice (empty skill = forget) — shared source of
        // truth with the set-chill-app chat skill via /os/preferences.
        function saveChillApp(activity, skill) {
            if (skill) S.chillApps[activity] = skill; else delete S.chillApps[activity];
            post('/os/preferences', { chill_activity: activity, chill_skill: skill || '' });
        }
        async function dialogState(id, state) { await post('/os/dialog/state', { id, state }); await fetchDialogs(); render(); }
        /** The window and every one opened from it, and from those: they close together, here as on the server. */
        function withOpened(id) {
            const all = [id];
            for (let i = 0; i < all.length; i++) S.dialogs.forEach((d) => { if (d.parentId === all[i] && !all.includes(d.id)) all.push(d.id); });
            return all;
        }
        // A window's page says on its root that it holds changes nobody saved (app-window-unsaved.js).
        // A frame taken off the page is asked nothing by the browser, so the shell asks.
        function holdsUnsaved(id) {
            const frame = wmLayer.querySelector('.os-win[data-id="' + id + '"] iframe');
            try { return frame.contentDocument.documentElement.hasAttribute('data-unsaved'); } catch (err) { return false; } // another origin (a web app)
        }
        /** The cross of a window, or Cancel on its page: asked about first when it, or one it opened, holds unsaved changes. */
        async function closeWindow(id) {
            const unsaved = withOpened(id).filter(holdsUnsaved);
            if (unsaved.length === 0 || await mayLose(unsaved)) { await dialogClose(id); return; }
            const d = S.dialogs.find((x) => x.id === unsaved[0]);
            if (d && d.state === 'minimized') await dialogState(d.id, 'normal');
            focusDialog(unsaved[0]);
        }
        /** Resolves to whether these windows may go with what was typed in them. */
        function mayLose(ids) {
            return new Promise((answer) => {
                const ask = document.createElement('dialog');
                ask.className = 'os-question';
                ask.setAttribute('aria-labelledby', 'os-unsaved-title');
                ask.innerHTML = '<h2 id="os-unsaved-title">' + esc(t('unsaved_title', 'Close without saving?')) + '</h2>'
                    + '<p>' + esc(t('unsaved_lead', 'There are unsaved changes:')) + '</p>'
                    + '<ul>' + S.dialogs.filter((d) => ids.includes(d.id)).map((d) => '<li>' + esc(titleOf(d)) + '</li>').join('') + '</ul>'
                    + '<form method="dialog" class="os-question__actions">'
                    + '<button value="close">' + esc(t('unsaved_close', 'Close without saving')) + '</button>'
                    + '<button class="is-primary" autofocus>' + esc(t('unsaved_stay', 'Stay')) + '</button></form>';
                ask.addEventListener('close', () => { ask.remove(); answer(ask.returnValue === 'close'); });
                document.body.appendChild(ask);
                ask.showModal();
            });
        }
        async function dialogClose(id) {
            delete S.pos[id]; delete winZ[id]; delete S.titles[id];
            leaving.add(id);
            holdStill();
            const r = await post('/os/dialog/close', { id });
            leaving.delete(id); // one the server keeps can be used again at once
            if (r && r.ok === true) {
                // Off screen from the answer itself, with all it opened, as the server closed them: the
                // list may be slow or fail, and a window it opened may still be on its way.
                const closed = withOpened(id);
                S.dialogs = S.dialogs.filter((d) => !closed.includes(d.id));
                dialogsKnown = ++dialogsAsked;
            }
            render();
            await fetchDialogs(); render();
        }
        // Windows asked to close, until the server has answered. Each goes with all it opened, also with one whose
        // opening is still on its way. Nobody would ask about what is typed there from now on, so they take nothing.
        const leaving = new Set();
        function holdStill() {
            const going = [...leaving].flatMap(withOpened);
            wmLayer.querySelectorAll('.os-win').forEach((win) => {
                win.inert = going.includes(win.dataset.id);
                if (win.inert && win.contains(document.activeElement)) document.activeElement.blur(); // a frame keeps the keyboard all the same
            });
        }

        function focusDialog(id) {
            S.focusedId = id;
            winZ[id] = ++zTop;
            wmLayer.querySelectorAll('.os-win').forEach(w => w.classList.toggle('focused', w.dataset.id === id));
            const n = wmLayer.querySelector('[data-id="' + id + '"]');
            if (n) n.style.zIndex = winZ[id];
            document.querySelectorAll('.os-task[data-id]').forEach(b => {
                const d = (S.dialogs || []).find(x => x.id === b.dataset.id);
                b.classList.toggle('active', b.dataset.id === id && d && d.state !== 'minimized');
            });
        }

        // A window is a place to work in, so it opens large; an app that is one form or one board
        // opens to fit it, and a document as large as the desktop.
        const WIN_SIZE = { Content: 'doc', Settings: 'form', Notes: 'form', 'tic-tac-toe': 'game' };
        function createWindow(d) {
            const node = document.createElement('div');
            const size = WIN_SIZE[d.skill];
            node.className = 'os-win' + (size ? ' os-win--' + size : '');
            node.dataset.id = d.id;
            node.innerHTML =
                '<div class="os-win__bar"><span class="os-win__title">' + '<span class="os-win__ico" data-tint="' + tintOf(d.skill) + '">' + ico(d.icon || 'app-window', 17) + '</span> ' + esc(titleOf(d)) + '</span>'
                + '<span class="os-win__ctl">'
                + '<button data-act="dlg-min" data-id="' + d.id + '" title="' + t('minimize', 'Minimize') + '">' + ico('minus', 18) + '</button>'
                + '<button data-maxbtn data-act="dlg-max" data-id="' + d.id + '" title="' + t('maximize', 'Maximize') + '">' + ico('square', 15) + '</button>'
                + '<button class="close" data-act="dlg-close" data-id="' + d.id + '" title="' + t('close', 'Close') + '">' + ico('x', 18) + '</button></span></div>'
                + '<div class="os-win__body"><iframe src="' + esc(d.entry || 'about:blank') + '" title="' + esc(d.title) + '"></iframe></div>'
                + ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'].map(dir => '<div class="os-win__rs" data-dir="' + dir + '"></div>').join('');
            node.addEventListener('mousedown', () => focusDialog(d.id));
            watchClosedApp(node.querySelector('iframe'));
            // A window opened at a record (?ref=), or one of an app's own (?window=), is named after
            // it: its page's own <title>, so five open user cards are told apart.
            if (typeof d.entry === 'string' && /[?&](ref|window)=/.test(d.entry)) {
                const frame = node.querySelector('iframe');
                frame.addEventListener('load', () => {
                    let title = '';
                    try { title = (frame.contentDocument && frame.contentDocument.title || '').trim(); } catch (err) {}
                    if (title === '') return;
                    const span = node.querySelector('.os-win__title');
                    const text = span ? [...span.childNodes].reverse().find((n) => n.nodeType === Node.TEXT_NODE) : null;
                    if (text) text.textContent = ' ' + title;
                    frame.title = title;
                    S.titles[d.id] = title;
                    const task = root.querySelector('.os-task[data-id="' + d.id + '"] span');
                    if (task) task.textContent = title;
                });
            }
            bindWindowDrag(node, d.id);
            bindWindowResize(node, d.id);
            winZ[d.id] = ++zTop;
            return node;
        }

        // An app the site turned off, or took from this person, answers its open window 403 with
        // X-Os-App-Closed. The shell then asks which windows are left: the server leaves that one
        // out of the list, so the window only prompts the question and decides nothing.
        function watchClosedApp(frame) {
            const recheck = () => fetchDialogs().then(render);
            frame.addEventListener('load', () => {
                try {
                    const win = frame.contentWindow;
                    const nav = win.performance.getEntriesByType('navigation')[0];
                    if (nav && nav.responseStatus === 403) { recheck(); return; }
                    const ask = win.fetch;
                    win.fetch = function () {
                        return ask.apply(win, arguments).then((res) => {
                            if (res.status === 403 && res.headers.has('X-Os-App-Closed')) recheck();
                            return res;
                        });
                    };
                } catch (err) { /* another origin (a web app): its answers are its own */ }
            });
        }

        // A window keeps its bar on screen (idea-os-window-placement-and-off-screen). The pointer
        // reports outside the browser while the button is held, and positions live in memory, so
        // a window dragged past the right or bottom edge was gone until a reload. Left and top
        // stop at the layer's edge as before; right and bottom leave WIN_KEEP px of the bar inside.
        const WIN_KEEP = 160, WIN_BAR = 48, WIN_GAP = 16;
        const gapIn = (lw) => lw <= 640 ? 0 : WIN_GAP;
        // A phone's window is the whole layer (shell.css): nothing to drag, and what a wider screen saved is kept for it.
        const fillsLayer = () => wmLayer.clientWidth > 0 && gapIn(wmLayer.clientWidth) === 0;
        function clampPos(x, y, w) {
            const lw = wmLayer.clientWidth, lh = wmLayer.clientHeight;
            if (!lw || !lh) return { x, y }; // the layer is hidden: nothing to measure against
            return {
                x: Math.max(0, Math.min(x, lw - Math.min(WIN_KEEP, w))),
                y: Math.max(0, Math.min(y, lh - WIN_BAR)),
            };
        }
        // Whether a window that stands here goes past the right or the bottom edge: a person may leave it so.
        const pastEdge = (x, y, w, h) => ({ pastRight: x + w > wmLayer.clientWidth, pastBottom: y + h > wmLayer.clientHeight });
        // Where a window stands in the layer as it is now. Its saved place is left as it is, so the window is back there
        // once there is room again. The buttons of a page are at its bottom: past an edge is only what a person put there.
        function standsAt(p, w, h) {
            const lw = wmLayer.clientWidth, lh = wmLayer.clientHeight;
            const at = clampPos(p.x, p.y, w);
            if (!lw || !lh) return at;
            return { x: p.pastRight ? at.x : Math.max(0, Math.min(at.x, lw - w)), y: p.pastBottom ? at.y : Math.max(0, Math.min(at.y, lh - h)) };
        }
        // Where a new window opens: centred in the layer and cascading, so a short screen does not
        // leave a third of itself empty above a cut-off window. The whole window stays inside: the
        // cascade steps 30px only while there is room for it, and syncDialogs has already capped
        // the node at the layer (inline max-width/max-height), so what is measured fits. The node
        // must be shown: a hidden one measures 0 by 0.
        function placeWindow(node, cascade) {
            const lw = wmLayer.clientWidth, lh = wmLayer.clientHeight;
            const w = node.offsetWidth, h = node.offsetHeight;
            if (!lw || !lh || !w) return null; // nothing to measure yet: place it once shown
            const within = (centre, step, room) => Math.max(0, Math.min(centre + step, room));
            return {
                x: within(Math.round((lw - w) / 2), cascade * 30, lw - w),
                y: within(Math.round((lh - h) / 2), cascade * 30, lh - h),
            };
        }
        // A browser resize re-syncs, once a frame, and every sync brings each shown window back
        // inside: that also covers a resize while the window layer was hidden, or the window minimized.
        let resizeFrame = 0;
        window.addEventListener('resize', () => {
            if (resizeFrame) return;
            resizeFrame = requestAnimationFrame(() => { resizeFrame = 0; if (!wmLayer.hidden) syncDialogs(); });
        });

        function bindWindowDrag(node, id) {
            const bar = node.querySelector('.os-win__bar');
            bar.addEventListener('dblclick', (e) => {
                if (e.target.closest('button')) return;
                const d = (S.dialogs || []).find(x => x.id === id);
                if (d) dialogState(id, d.state === 'maximized' ? 'normal' : 'maximized');
            });
            bar.addEventListener('mousedown', (e) => {
                if (e.target.closest('button')) return;
                const d = (S.dialogs || []).find(x => x.id === id);
                if (d && d.state === 'maximized') return; // no drag when fullscreen
                focusDialog(id);
                if (fillsLayer()) return;
                const startX = e.clientX, startY = e.clientY;
                const ox = node.offsetLeft, oy = node.offsetTop; // where it is seen: its saved place may be of a bigger screen
                // Laid over the windows once the pointer moves: from the press on, it would take the
                // second click of a double one.
                const ov = document.createElement('div'); ov.className = 'os-drag-ov';
                const move = (ev) => {
                    // Over: the layer became a phone's while the button is held, or the release went to the page inside.
                    if (!ev.buttons || fillsLayer()) { up(); return; }
                    if (!ov.isConnected) document.body.appendChild(ov);
                    const at = clampPos(ox + (ev.clientX - startX), oy + (ev.clientY - startY), node.offsetWidth);
                    node.style.left = at.x + 'px'; node.style.top = at.y + 'px';
                    S.pos[id] = Object.assign({}, S.pos[id], at, pastEdge(at.x, at.y, node.offsetWidth, node.offsetHeight)); // keep resized w/h
                };
                const up = () => { window.removeEventListener('mousemove', move); window.removeEventListener('mouseup', up); ov.remove(); };
                window.addEventListener('mousemove', move); window.addEventListener('mouseup', up);
                e.preventDefault();
            });
        }

        // Drag any edge/corner to resize (mirrors the native WM's border hit
        // zones). Size joins x/y in S.pos so syncDialogs re-applies it; the
        // overlay shields the iframe from eating mousemove, like window drag.
        function bindWindowResize(node, id) {
            node.querySelectorAll('.os-win__rs').forEach(h => h.addEventListener('mousedown', (e) => {
                const d = (S.dialogs || []).find(x => x.id === id);
                if ((d && d.state === 'maximized') || fillsLayer()) return;
                focusDialog(id);
                const dir = h.dataset.dir;
                const sideways = /[ew]/.test(dir), upright = /[ns]/.test(dir);
                const startX = e.clientX, startY = e.clientY;
                const ox = node.offsetLeft, oy = node.offsetTop;
                const ow = node.offsetWidth, oh = node.offsetHeight;
                const ov = document.createElement('div'); ov.className = 'os-drag-ov';
                ov.style.cursor = getComputedStyle(h).cursor; document.body.appendChild(ov);
                const move = (ev) => {
                    // Over: the layer became a phone's while the button is held, or the release went to the page inside.
                    if (!ev.buttons || fillsLayer()) { up(); return; }
                    // The layer is measured on every move: the browser may shrink while the button is
                    // held (review, os#71). The floors match .os-win min-width/min-height and syncDialogs,
                    // lowered by a smaller layer; the bar stays on screen as clampPos keeps it for a drag;
                    // a window grows no further than the layer, since the pointer reports outside it.
                    const lw = wmLayer.clientWidth, lh = wmLayer.clientHeight;
                    const gap = gapIn(lw), MIN_W = Math.max(1, Math.min(260, lw - gap)), MIN_H = Math.max(1, Math.min(160, lh - gap));
                    const MAX_X = Math.max(0, lw - WIN_KEEP), MAX_Y = Math.max(0, lh - WIN_BAR);
                    const dx = ev.clientX - startX, dy = ev.clientY - startY;
                    let x = ox, y = oy, w = ow, hh = oh;
                    if (dir.includes('e')) w = ow + dx;
                    if (dir.includes('s')) hh = oh + dy;
                    if (dir.includes('w')) { w = ow - dx; x = ox + dx; }
                    if (dir.includes('n')) { hh = oh - dy; y = oy + dy; }
                    if (w < MIN_W) { if (dir.includes('w')) x -= MIN_W - w; w = MIN_W; }
                    if (hh < MIN_H) { if (dir.includes('n')) y -= MIN_H - hh; hh = MIN_H; }
                    if (x < 0) { w += x; x = 0; }
                    if (y < 0) { hh += y; y = 0; }
                    if (x > MAX_X) { w += x - MAX_X; x = MAX_X; }
                    if (y > MAX_Y) { hh += y - MAX_Y; y = MAX_Y; }
                    if (dir.includes('e')) w = Math.max(MIN_W, Math.min(w, lw - x));
                    if (dir.includes('s')) hh = Math.max(MIN_H, Math.min(hh, lh - y));
                    node.style.left = x + 'px'; node.style.top = y + 'px';
                    // Only the axis being dragged changes: a window that a small layer moved or capped keeps
                    // its own place and size on the other one (review, os#71 and os#117).
                    if (sideways) node.style.width = w + 'px';
                    if (upright) node.style.height = hh + 'px';
                    const past = pastEdge(x, y, w, hh);
                    S.pos[id] = Object.assign({ x, y }, S.pos[id],
                        sideways && { x, w, pastRight: past.pastRight }, upright && { y, h: hh, pastBottom: past.pastBottom });
                };
                const up = () => { window.removeEventListener('mousemove', move); window.removeEventListener('mouseup', up); ov.remove(); };
                window.addEventListener('mousemove', move); window.addEventListener('mouseup', up);
                e.preventDefault(); e.stopPropagation();
            }));
        }

        // Reconcile #wm-layer with S.dialogs without recreating iframes (preserves state).
        function syncDialogs() {
            // Windows live in Focus and Chill (leisure apps: game, music, video).
            const showWindows = windowsShown();
            wmLayer.hidden = !showWindows;
            if (!showWindows) return;
            const dialogs = S.dialogs || [];
            const ids = dialogs.map(d => d.id);
            Array.from(wmLayer.children).forEach(n => { if (!ids.includes(n.dataset.id)) n.remove(); });
            let cascade = 0;
            dialogs.forEach(d => {
                let node = wmLayer.querySelector('[data-id="' + d.id + '"]');
                if (!node) { node = createWindow(d); wmLayer.appendChild(node); }
                const max = d.state === 'maximized';
                node.classList.toggle('max', max);
                node.classList.toggle('focused', d.id === S.focusedId && d.state !== 'minimized'); // the one in front
                node.style.display = (d.state === 'minimized') ? 'none' : 'flex';
                node.style.zIndex = winZ[d.id] || (100 + (d.order || 0));
                const mb = node.querySelector('[data-maxbtn]');
                if (mb) { mb.dataset.act = max ? 'dlg-restore' : 'dlg-max'; mb.title = max ? t('restore', 'Restore') : t('maximize', 'Maximize'); mb.innerHTML = ico(max ? 'minimize-2' : 'square', 15); }
                if (max) {
                    // Clear ALL inline geometry: inline styles would beat .max's inset:0/auto.
                    node.style.left = ''; node.style.top = ''; node.style.width = ''; node.style.height = '';
                    node.style.minWidth = ''; node.style.minHeight = ''; node.style.maxWidth = ''; node.style.maxHeight = '';
                } else if (d.state !== 'minimized') {
                    // Placed when first shown (a minimized one waits: hidden, it measures 0 by 0);
                    // a saved position is held against the layer on every sync, so a window the browser
                    // shrank past while hidden, minimized or maximized comes back whole (standsAt).
                    // A maximized window is left alone: its saved position is where it restores to.
                    // .os-win's 260x160 minimum yields to a smaller layer, as the resize floors do,
                    // and no window is larger than the layer: a big one (or one resized on a bigger
                    // screen) keeps its controls in reach. Its saved size is kept, so it comes back
                    // when the browser grows again.
                    const lw = wmLayer.clientWidth, lh = wmLayer.clientHeight;
                    const gap = gapIn(lw);
                    node.style.minWidth = lw ? Math.max(1, Math.min(260, lw - gap)) + 'px' : '';
                    node.style.minHeight = lh ? Math.max(1, Math.min(160, lh - gap)) + 'px' : '';
                    node.style.maxWidth = lw ? Math.max(1, lw - gap) + 'px' : '';
                    node.style.maxHeight = lh ? Math.max(1, lh - gap) + 'px' : '';
                    if (fillsLayer()) {
                        Object.assign(node.style, { left: '0', top: '0', width: '', height: '' });
                        cascade++;
                        return;
                    }
                    if (!S.pos[d.id]) {
                        node.style.width = ''; node.style.height = '';
                        const at = placeWindow(node, cascade);
                        if (at) S.pos[d.id] = at;
                    }
                    const p = S.pos[d.id];
                    if (p) {
                        node.style.width = p.w ? p.w + 'px' : ''; node.style.height = p.h ? p.h + 'px' : '';
                        const at = standsAt(p, node.offsetWidth || p.w || WIN_KEEP, node.offsetHeight);
                        node.style.left = at.x + 'px'; node.style.top = at.y + 'px';
                    }
                }
                cascade++;
            });
            holdStill();
            drawIcons();
        }

        // The windows and the graph lie beside the desktop, not in it, and a press inside a window's page only takes the focus away.
        // On the click, once it has done its own: drawn anew at the press, a window's button would lose it.
        document.addEventListener('click', (e) => { if (!e.composedPath().includes(root)) closeAccountMenu(); });
        window.addEventListener('blur', closeAccountMenu);
        wmLayer.addEventListener('click', (e) => {
            const t = e.target.closest('[data-act]'); if (!t) return;
            const id = t.dataset.id;
            if (t.dataset.act === 'dlg-min') dialogState(id, 'minimized');
            else if (t.dataset.act === 'dlg-max') dialogState(id, 'maximized');
            else if (t.dataset.act === 'dlg-restore') dialogState(id, 'normal');
            else if (t.dataset.act === 'dlg-close') closeWindow(id);
        });

        // ---------- events ----------
        root.addEventListener('click', (e) => {
            // A click anywhere outside the layout switch closes its dropdown.
            if (S.layoutMenu && !e.target.closest('.os-layoutswitch')) { S.layoutMenu = false; render(); }
            if (!e.target.closest('.os-accountswitch')) closeAccountMenu();
            // Click the modal backdrop (not its panel) closes the node editor.
            if (e.target.id === 'we-backdrop') { S.nodeEditor = null; render(); return; }
            // The popover's backdrop lies over the button that adds: a press there is for the popover's node.
            const adds = e.target.id === 'nodepop-backdrop' && document.elementsFromPoint(e.clientX, e.clientY).map((el) => el.closest('.os-weave-add')).find(Boolean);
            if (e.target.id === 'nodepop-backdrop' && !adds) { S.nodePop = null; render(); return; }
            const t = adds || e.target.closest('[data-act]'); if (!t) return;
            const act = t.dataset.act;
            if (act === 'mode') { if (!ASSISTANT) return; S.mode = t.dataset.mode; blip(620); if (S.mode === 'ambient') { S.proactiveUnseen = 0; S._focusInput = TYPES; } if (S.mode === 'focus') S._focusLauncher = TYPES; render(); if (S.mode === 'focus' || S.mode === 'chill') { fetchDialogs().then(render); if (S.mode === 'focus') fetchWebApps().then(render); if (S.mode === 'chill') watchProcesses(); } if (S.mode === 'ambient') refreshHistory(); }
            else if (act === 'xray') { if (!IS_OPERATOR) return; S.xray = !S.xray; blip(700); render(); }
            else if (act === 'theme-mode') { setThemeMode(t.dataset.mode); blip(640); render(); }
            else if (act === 'account-menu') { blip(620); toggleAccountMenu(!S.accountMenu); }
            else if (act === 'sign-out') signOut();
            else if (act === 'layout-menu') { S.layoutMenu = !S.layoutMenu; blip(620); render(); }
            else if (act === 'set-layout') { S.layoutMenu = false; setInputLayout(t.dataset.code); blip(700); render(); }
            else if (act === 'ambient-view') {
                const v = t.dataset.view === 'workspace' ? 'workspace' : 'chat';
                if (v !== S.ambientView) { S.ambientView = v; try { localStorage.setItem('semitexa_os_ambient_view', v); } catch (e) {} if (v === 'workspace') weaveLoaded = false; }
                blip(620); render();
            }
            else if (act === 'weave-save') { weaveSaveNode(); }
            else if (act === 'weave-cancel') { S.nodeEditor = null; render(); }
            else if (act === 'weave-add' || act === 'weave-add-open') { S.nodeEditor = { adding: true, parent: S.nodeEditor?.node || weaveAddTo() }; S.nodePop = null; S._popFocus = true; render(); }
            else if (act === 'weave-add-save') { weaveAddNode(); }
            else if (act === 'weave-zoom-in') { weaveZoom(1.4); }
            else if (act === 'weave-zoom-out') { weaveZoom(1 / 1.4); }
            else if (act === 'weave-fit') { weaveFit(500, 70); }
            else if (act === 'pop-add-save') { popAdd(); }
            else if (act === 'pop-edit') { const n = S.nodePop && S.nodePop.node; S.nodePop = null; if (n) openNodeEditor(n); }
            else if (act === 'pop-remove') { popRemove(); }
            else if (act === 'pop-focus') { const pn = S.nodePop && S.nodePop.node; if (pn) weaveFocusOn(pn.id, pn.label); }
            else if (act === 'weave-unfocus') { weaveFocusClear(); }
            else if (act === 'chatdock-toggle') { setChatDock(S.chatDock === 'open' ? 'collapsed' : 'open'); if (S.chatDock === 'open') { S._focusInput = true; S.proactiveUnseen = 0; } blip(600); render(); }
            else if (act === 'submit') { S._focusInput = true; submit(); }
            else if (act === 'suggest') { S.input = t.dataset.text; S._focusInput = true; render(); }
            else if (act === 'run-skill') {
                // A Chill chip with a remembered app opens it DIRECTLY — the
                // planner only runs on first use or after a "change it" reset.
                const activity = t.dataset.chill || '';
                const remembered = activity && S.chillApps[activity];
                if (remembered) { openChillApp(activity, remembered, t.dataset.text); }
                else {
                    if (activity) S._chillPending = activity; // remember what this intent was for
                    if (S.mode !== 'ambient' && S.chatDock === 'collapsed') setChatDock('open');
                    S.queue.push(message(t.dataset.text)); S._focusInput = true; render(); processQueue();
                }
            }
            else if (act === 'open-dialog') { openDialog(t.dataset.skill); }
            else if (act === 'open-webapp') { openWebApp(t.dataset.id); }
            else if (act === 'remove-webapp') { removeWebApp(t.dataset.id); }
            else if (act === 'launcher-ask') { askFromLauncher(); }
            else if (act === 'launcher-clear') { const li = document.getElementById('launcher-input'); if (li) li.value = ''; filterLauncher(''); if (li) li.focus(); }
            else if (act === 'open-calendar') {
                // Open the Calendar dialog in Focus — or focus it if already open.
                fetchDialogs().then(function () {
                    const existing = (S.dialogs || []).find(function (d) { return d.skill === 'Calendar'; });
                    if (existing) {
                        S.mode = 'focus'; render();
                        existing.state === 'minimized'
                            ? dialogState(existing.id, 'normal').then(function () { focusDialog(existing.id); })
                            : focusDialog(existing.id);
                    } else {
                        openDialog('Calendar').then(function () { S.mode = 'focus'; render(); });
                    }
                });
            }
            else if (act === 'task-click') {
                const id = t.dataset.id; const d = (S.dialogs || []).find(x => x.id === id);
                if (!d) return;
                if (d.state === 'minimized') { dialogState(id, 'normal').then(() => focusDialog(id)); }
                else if (S.focusedId === id) { dialogState(id, 'minimized'); }
                else { focusDialog(id); }
            }
            else if (act === 'dlg-open-another') { const sk = t.dataset.skill; finish(S.run.later); S.run = null; S.queue.shift(); openDialog(sk).then(() => { S.mode = 'focus'; render(); refreshPrefs(); }); refreshHistory(); processQueue(); }
            else if (act === 'dlg-switch') {
                const sk = t.dataset.skill; finish(S.run.later); S.run = null; S.queue.shift(); S.mode = 'focus';
                fetchDialogs().then(() => {
                    render();
                    const d = (S.dialogs || []).find(x => x.skill === sk);
                    if (d) { d.state === 'minimized' ? dialogState(d.id, 'normal').then(() => focusDialog(d.id)) : focusDialog(d.id); }
                    refreshPrefs();
                });
                refreshHistory(); processQueue();
            }
            else if (act === 'approve') approve();
            else if (act === 'send-again') { S.run = null; processQueue(); }
            else if (act === 'dismiss') { finish(S.run.later); S.run = null; S._chillPending = null; S.surfaces = []; S.queue.shift(); refreshHistory(); refreshPrefs(); showNewWindows(); processQueue(); }
            else if (act === 'close-surface') { S.surfaces = S.surfaces.filter(x => x.id !== t.dataset.id); render(); }
        });
        root.addEventListener('keydown', (e) => {
            // The code of a key an input method took for the word it is putting together. Not isComposing:
            // a phone's keyboard may send its Enter, which is meant for us, with the last word still open.
            if (e.keyCode === 229) return;
            if (e.target.id === 'intent-input' && e.key === 'Enter') { e.preventDefault(); S._focusInput = true; submit(); }
            else if (e.target.id === 'launcher-input') {
                if (e.key === 'Enter') { e.preventDefault(); openFirstLauncherMatch(); }
                else if (e.key === 'Escape') { e.preventDefault(); e.target.value = ''; filterLauncher(''); }
            }
            else if (S.accountMenu && e.key === 'Escape' && e.target.closest('.os-accountswitch')) { e.preventDefault(); toggleAccountMenu(false); }
            else if (e.target.closest('.os-nodepop, .os-nedit')) {
                if (e.key === 'Escape') { e.preventDefault(); S.nodePop = S.nodeEditor = null; render(); }
                else if (e.key === 'Enter' && ['pop-title', 'we-add-title'].includes(e.target.id)) { e.preventDefault(); if (S.nodePop) popAdd(); else weaveAddNode(); }
            }
        });
        root.addEventListener('input', (e) => {
            if (e.target.id === 'intent-input') S.input = e.target.value;
            else if (e.target.id === 'launcher-input') filterLauncher(e.target.value);
        });

        // Web mode: the Settings iframe posts a message to its parent shell so a
        // rename takes effect everywhere without a reload. (In OS mode Settings is
        // a separate native window whose parent is NOT the shell — this never
        // fires there; the focus re-sync below covers that case instead.)
        window.addEventListener('message', (e) => {
            const m = e.data;
            if (m && m.type === 'os:weave-changed') {
                markWeaveStale(); // a Files-app attach (or other embedded surface) grew the graph
            }
            if (m && m.type === 'os:prefs-changed') {
                if (m.assistantName) boot.assistantName = m.assistantName;
                if (m.userName) boot.userName = m.userName;
                if (m.locale) refreshPrefs(); // another language: the server is asked which, and the page is loaded again
                render();
            }
            // Only a window of this shell, from this origin, may ask for what follows.
            const from = e.origin === window.location.origin
                ? Array.from(wmLayer.querySelectorAll('.os-win')).find((w) => w.querySelector('iframe').contentWindow === e.source) : null;
            if (!m || !from) return;
            const parentId = from.dataset.id;
            // Cancel in a form that fills the window (app-window-unsaved.js).
            if (m.type === 'os:close-dialog') closeWindow(parentId);
            // A record of an app, or a window it names (a link with ?ref= or ?window=, see
            // app-window-links.js), as a child window of the one that asks. A link the server cannot
            // map to an app is followed by the page that asked, which knows whether the person has
            // gone elsewhere since.
            if (m.type === 'os:open-dialog' && typeof m.href === 'string') {
                let to;
                try { to = new URL(m.href, window.location.href); } catch (err) { return; }
                if (to.origin !== window.location.origin) return;
                const tell = (type, opened) => { try { e.source.postMessage({ type: type, id: m.id, opened: opened }, window.location.origin); } catch (err) {} };
                tell('os:open-dialog-taken', false);
                post('/os/dialog/open', { href: to.pathname + to.search, parentId: parentId }).then(async (r) => {
                    const opened = !!(r && r.dialog);
                    // On screen first, from the answer itself: the list may be slow or fail. Not once
                    // the window that asked is closed: the server closed this one with it.
                    if (opened && S.dialogs.some((d) => d.id === parentId)) {
                        dialogsKnown = ++dialogsAsked;
                        inPage.add(r.dialog.id); // beside the window that opened it, whatever the bridge says later
                        if (!S.dialogs.some((d) => d.id === r.dialog.id)) S.dialogs = [...S.dialogs, r.dialog];
                        S.mode = 'focus'; render();
                    }
                    tell('os:open-dialog-done', opened);
                    if (opened) { await fetchDialogs(); render(); }
                });
            }
        });

        // OS mode: apps are separate native windows, so cross-window state can't
        // ride postMessage. The server (/os/preferences) is the source of truth,
        // so re-sync from it whenever the shell window regains focus — e.g. after
        // the user finishes in a native Settings window and switches back.
        window.addEventListener('focus', () => { if (isOsMode()) refreshPrefs(); });

        // Boot-time prefs sync — also reconciles the browser's timezone with the
        // server preference (see refreshPrefs), independent of the first intent.
        refreshPrefs();

        setInterval(() => { S.clock = new Date(); { const c = root.querySelector('.os-clock__time'); if (c) c.textContent = fmtTime(S.clock); const dt = root.querySelector('.os-clock__date'); if (dt) dt.textContent = fmtDate(S.clock); } if (S.themeMode === 'auto') applyThemeMode(); }, 1000);

        // The last session's log (OS-owned), for X-Ray and Chill's list.
        read('/os/snapshot')
            .then(r => r.json()).then(s => {
                S.snapshot = s;
                if (Array.isArray(s.recent) && s.recent.length) {
                    S.log = s.recent.slice().reverse().map(e => ({ t: 'session · ' + (e.skill || e.intent || e.decision), tone: 'mute' }));
                }
                render();
            }).catch(() => {});

        takeUnsent();
        window.addEventListener('pagehide', (e) => {
            keepUnsent();
            if (!e.persisted) return;
            whoseAsked++; // an answer that comes while it goes would open it to whoever comes next
            shut(true);
        });
        window.addEventListener('pageshow', (e) => {
            if (!e.persisted) return;
            clearTimeout(asked); asked = 0; // a load it had begun ended when the page was left
            cameBack(); whoseIsIt();
        });
        render();
        // Resolve the window-hosting mode (bridge probe) BEFORE restoring dialogs
        // so OS-mode windows are promoted to native from the first paint instead
        // of flashing as iframes first. In web mode probeBridge resolves at once.
        const bridgeProbed = probeBridge();
        bridgeProbed.then(() => {
            // It lands with the conversation, suggestions, open windows and the launcher's web apps
            // restored, whatever the mode: its tab is not the only way into Focus.
            refreshHistory(); refreshSuggestions(); arrive(); fetchWebApps().then(render);
        });
        // Proactive-message poll — seed the cursor first (no toast for history),
        // then watch for the assistant speaking first (e.g. a task finished).
        pollProactive();
        setInterval(pollProactive, 6000);
        // Apply any active skin on boot, and re-check on the poll cadence so a
        // skin generated by a chat intent takes effect within a few seconds.
        applySkin();
        setInterval(applySkin, 4000);
        // Whose desktop this is, and who it acts as (OsActBanner). When somebody else signs in in another tab, or
        // starts or leaves an act there, this one still shows the person it was opened for.
        const actsAs = () => document.querySelector('[data-os-acting]')?.dataset.osActing || '';
        const whose = () => (boot.account || '') + '/' + actsAs();
        if ('BroadcastChannel' in window) {
            const tabs = new BroadcastChannel('semitexa-os-acting');
            tabs.onmessage = (e) => {
                if (e.data === whose()) return;
                // It goes now: whose desktop this is comes before a new token some window shows, or a text nobody saved.
                wmLayer.querySelectorAll('iframe').forEach((f) => { try { ['data-keep', 'data-unsaved'].forEach((held) => f.contentDocument.documentElement.removeAttribute(held)); } catch (err) {} }); // a page of another origin
                window.location.reload();
            };
            const tell = () => tabs.postMessage(whose());
            if (document.readyState === 'complete') tell(); else window.addEventListener('load', tell);
        }
        if (S.mode === 'chill') watchProcesses(); // it lands there after a change of language
        // Keep the Chill processes panel live while it's open (task progress ticks).
        setInterval(() => { if (S.mode === 'chill' && !procFeedLive) refreshProcesses().then(render); }, 3500);
    })();
