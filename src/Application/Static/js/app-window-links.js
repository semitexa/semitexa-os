/*
 * Inside a Semitexa OS window: a link to a record of an app (a same-origin
 * href carrying ?ref=) opens that record in its own child window, the way a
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
        if (url.origin !== window.location.origin || !url.searchParams.get('ref')) return;
        // As a path alone, //name/... is another host: no app's record, and the browser follows it right.
        if (url.pathname.indexOf('//') === 0) return;
        e.preventDefault();
        // The whole address, so a link no app claims keeps its fragment.
        var href = url.href;
        // A second click while the shell has not answered: its timer would outlive the answer.
        if (href in pending) return;
        pending[href] = window.setTimeout(function () { delete pending[href]; window.location.href = href; }, 800);
        window.parent.postMessage({ type: 'os:open-dialog', href: href }, window.location.origin);
    });
    // The shell says it took the link; a parent that is not the shell says
    // nothing, and the link is followed here after a moment.
    var pending = {};
    window.addEventListener('message', function (e) {
        var m = e.data;
        if (e.origin !== window.location.origin || !m || m.type !== 'os:open-dialog-taken' || !(m.href in pending)) return;
        window.clearTimeout(pending[m.href]);
        delete pending[m.href];
    });
})();
