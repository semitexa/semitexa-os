/*
 * Inside a Semitexa OS window: a link to a record of an app (a same-origin
 * href carrying ?ref=), or to a window the app names (?window=, #[AppWindow]),
 * opens in its own child window, the way a
 * desktop opens a document, instead of replacing this window's page. The
 * shell asks the server which app the link belongs to; a link no app claims
 * is followed here as before. Outside the shell (no parent frame) nothing
 * changes. Loaded by the OS window layout.
 */
(function () {
    'use strict';
    if (window.parent === window) return;
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return;
        var url;
        try { url = new URL(a.getAttribute('href'), window.location.href); } catch (err) { return; }
        if (url.origin !== window.location.origin || !(url.searchParams.get('ref') || url.searchParams.get('window'))) return;
        // As a path alone, //name/... is another host: no app's record, and the browser follows it right.
        if (url.pathname.indexOf('//') === 0) return;
        e.preventDefault();
        // The whole address, so a link no app claims keeps its fragment.
        var href = url.href;
        if (waiting && waiting.href === href) return; // a second click on it
        forget();
        // A parent that is not the shell says nothing: the link is followed here after a moment.
        // The id tells its answers from those to an earlier click on the same link.
        waiting = { id: String(Math.random()), href: href, timer: window.setTimeout(follow, 800) };
        window.parent.postMessage({ type: 'os:open-dialog', id: waiting.id, href: href }, window.location.origin);
    });
    // The last link the shell was asked to open; only that one may still be followed here.
    var waiting = null;
    function forget() {
        if (waiting) window.clearTimeout(waiting.timer);
        waiting = null;
    }
    function follow() {
        var href = waiting.href;
        forget();
        window.location.href = href;
    }
    // The person is on the way to another page: a late answer must not take them back.
    window.addEventListener('beforeunload', forget);
    window.addEventListener('message', function (e) {
        var m = e.data;
        if (e.origin !== window.location.origin || e.source !== window.parent || !m || !waiting || m.id !== waiting.id) return;
        if (m.type === 'os:open-dialog-taken') {
            window.clearTimeout(waiting.timer);
            waiting.timer = window.setTimeout(follow, 15000); // the shell's own request is stuck
        } else if (m.type === 'os:open-dialog-done') {
            if (m.opened) forget(); else follow();
        }
    });
})();
