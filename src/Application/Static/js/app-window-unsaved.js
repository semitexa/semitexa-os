/*
 * Inside a Semitexa OS window: whether its page holds changes nobody saved, and what Cancel does.
 *
 * While a form on the page holds some, <html data-unsaved> says so. The shell reads it before it
 * closes the window and asks first (shell.js); anything else that takes the page away, F5 or a
 * window of its own closed, the browser asks about in its own words. A page with a form of its own
 * kind sets and clears the attribute itself. A window declared with #[AppWindow(askUnsaved: false)]
 * has no <html data-asks-unsaved>, and its page never says it.
 *
 * Cancel closes the window: the shell is asked to; a window of its own closes itself, or goes back
 * where the browser does not let it.
 */
(function () {
    'use strict';
    var html = document.documentElement;
    if (html.hasAttribute('data-asks-unsaved')) {
        document.addEventListener('ui-form:dirty', function () {
            html.toggleAttribute('data-unsaved', document.querySelector('[data-ui-form-dirty]') !== null);
        });
    }
    var asked = false; // the browser has, and the person stays
    window.addEventListener('beforeunload', function (e) {
        if (!html.hasAttribute('data-unsaved')) return;
        e.preventDefault();
        asked = true;
    });
    document.addEventListener('ui-form:cancel', function () {
        if (window.parent !== window) {
            window.parent.postMessage({ type: 'os:close-dialog' }, window.location.origin);
            return;
        }
        asked = false;
        window.close();
        // Still here: a browser closes only a window that was opened as one.
        window.setTimeout(function () {
            if (asked) return;
            if (window.history.length > 1) window.history.back(); else window.location.href = '/os';
        }, 200);
    });
})();
